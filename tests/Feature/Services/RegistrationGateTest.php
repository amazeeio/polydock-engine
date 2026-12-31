<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Events\PolydockAppInstanceStatusChanged;
use App\Filament\Admin\Resources\ApiTokenResource\Pages\ListApiTokens;
use App\Filament\Admin\Resources\UserRemoteRegistrationResource\Pages\ListUserRemoteRegistrations;
use App\Jobs\ProcessPolydockAppInstanceJobs\Create\PreCreateJob;
use App\Jobs\ProcessUserRemoteRegistration;
use App\Mail\AppInstanceReadyMail;
use App\Models\PolydockAppInstance;
use App\Models\PolydockStore;
use App\Models\PolydockStoreApp;
use App\Models\RegistrationLimits;
use App\Models\User;
use App\Models\UserRemoteRegistration;
use App\Polydock\Core\Enums\PolydockAppInstanceStatus;
use App\Services\RegistrationGate;
use Database\Seeders\SuperAdminRoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\SlackAlerts\Jobs\SendToSlackChannelJob;
use Tests\TestCase;

/**
 * The gate is what stands between a signup flood and the shared clusters.
 */
class RegistrationGateTest extends TestCase
{
    use RefreshDatabase;

    private PolydockStoreApp $storeApp;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Cache::flush();

        config([
            'polydock.registration.daily_cap' => 0,
            'polydock.registration.weekly_cap' => 0,
            'polydock.registration.lookalike_days' => 0,
        ]);

        $this->storeApp = PolydockStoreApp::factory()->create([
            'polydock_store_id' => PolydockStore::factory()->create()->id,
            'available_for_trials' => true,
        ]);
    }

    private function signUp(string $email, string $name = 'Unique Name', ?int $tokenId = null): UserRemoteRegistration
    {
        [$first, $last] = explode(' ', $name, 2);

        $registration = UserRemoteRegistration::create([
            'email' => $email,
            'status' => UserRemoteRegistrationStatusEnum::PENDING,
            'source' => 'api: partner',
            'api_token_id' => $tokenId,
            'request_data' => [
                'register_type' => 'REQUEST_TRIAL',
                'email' => $email,
                'first_name' => $first,
                'last_name' => $last,
                'trial_app' => $this->storeApp->uuid,
                'aup_and_privacy_acceptance' => 1,
                'opt_in_to_product_updates' => 1,
            ],
        ]);

        return $this->process($registration);
    }

    private function process(UserRemoteRegistration $registration): UserRemoteRegistration
    {
        new ProcessUserRemoteRegistration($registration)->handle();

        return $registration->refresh();
    }

    public function test_signups_over_the_daily_cap_are_held_and_create_nothing(): void
    {
        config(['polydock.registration.daily_cap' => 2]);

        $this->signUp('alpha@example.com');
        $this->signUp('bravo@example.com');
        $held = $this->signUp('charlie@example.com');

        self::assertTrue($held->isHeld());
        self::assertSame(RegistrationHoldReason::DAILY_CAP, $held->held_reason);
        self::assertSame(2, PolydockAppInstance::count());
        self::assertFalse(User::where('email', 'charlie@example.com')->exists());
    }

    public function test_the_weekly_cap_outlasts_the_day(): void
    {
        config(['polydock.registration.daily_cap' => 5, 'polydock.registration.weekly_cap' => 1]);

        $this->signUp('alpha@example.com');
        $this->travel(2)->days();

        self::assertSame(RegistrationHoldReason::WEEKLY_CAP, $this->signUp('bravo@example.com')->held_reason);
    }

    public function test_a_held_signup_tells_the_caller_why_it_is_waiting(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $this->signUp('alpha@example.com');
        $held = $this->signUp('bravo@example.com');

        $this->getJson("/api/register/{$held->uuid}")
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('result_data.result_type', 'trial_delayed')
            ->assertJsonPath('result_data.message', RegistrationGate::DELAYED_MESSAGE);
    }

    public function test_a_signup_held_by_a_pause_keeps_its_place_under_the_token_cap(): void
    {
        $token = User::factory()->create()->createToken('partner', ['registrations.create'])->accessToken;
        $token->forceFill(['daily_registration_cap' => 1])->save();
        $limits = RegistrationLimits::create(['id' => 1, 'signups_paused' => true]);
        $older = $this->signUp('alpha@example.com', tokenId: $token->id);
        $limits->update(['signups_paused' => false]);

        self::assertSame(RegistrationHoldReason::TOKEN_DAILY_CAP, $this->signUp('bravo@example.com', tokenId: $token->id)->held_reason);
        Artisan::call('polydock:release-held-registrations');
        self::assertFalse($older->refresh()->isHeld());
    }

    public function test_a_token_cap_only_limits_that_token(): void
    {
        $limited = $this->token(1);
        $other = $this->token(null);

        $this->signUp('alpha@example.com', tokenId: $limited);

        self::assertSame(RegistrationHoldReason::TOKEN_DAILY_CAP, $this->signUp('bravo@example.com', tokenId: $limited)->held_reason);
        self::assertNull($this->signUp('charlie@example.com', tokenId: $other)->held_at);
    }

    public function test_the_system_cap_applies_on_top_of_a_token_cap(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $token = $this->token(50);

        $this->signUp('alpha@example.com');

        self::assertSame(RegistrationHoldReason::DAILY_CAP, $this->signUp('bravo@example.com', tokenId: $token)->held_reason);
    }

    public function test_signups_from_a_revoked_token_wait_for_an_admin(): void
    {
        self::assertSame(RegistrationHoldReason::TOKEN_REVOKED, $this->signUp('alpha@example.com', tokenId: 999)->held_reason);
    }

    #[DataProvider('repeatSignups')]
    public function test_repeat_signups_are_held(string $email, string $name): void
    {
        config(['polydock.registration.lookalike_days' => 30]);
        $this->signUp('marta.k.2024@gmail.com', 'Marta Kowal');

        self::assertSame(RegistrationHoldReason::LOOKALIKE, $this->signUp($email, $name)->held_reason);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function repeatSignups(): array
    {
        return [
            'other digits' => ['marta.k.2025.7@gmail.com', 'Someone Else'],
            'no dots' => ['martak@gmail.com', 'Someone Else'],
            'plus tag' => ['marta.k.2024+two@googlemail.com', 'Someone Else'],
            'same name' => ['different@example.com', 'marta  KOWAL'],
        ];
    }

    #[DataProvider('differentSignups')]
    public function test_different_people_are_not_held(string $email, string $name): void
    {
        config(['polydock.registration.lookalike_days' => 30]);
        $this->signUp('marta.k.2024@gmail.com', 'Marta Kowal');
        $this->signUp('anna1@example.com', 'Anna One');

        self::assertNull($this->signUp($email, $name)->held_at);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function differentSignups(): array
    {
        return [
            'same person again' => ['marta.k.2024@gmail.com', 'Marta Kowal'],
            'other domain' => ['marta.k@example.com', 'Someone Else'],
            'short name' => ['anna2@example.com', 'Anna Two'],
            'digits only' => ['12345@example.com', 'Num Ber'],
        ];
    }

    public function test_cap_holds_are_released_when_there_is_room_but_repeats_are_not(): void
    {
        config(['polydock.registration.daily_cap' => 1, 'polydock.registration.lookalike_days' => 30]);
        $this->signUp('alpha@example.com', 'Al Pha');
        $capped = $this->signUp('bravo@example.com', 'Bra Vo');
        $repeat = $this->signUp('alpha2@example.com', 'Oth Er');

        $this->release();
        self::assertTrue($capped->refresh()->isHeld());

        $this->travel(25)->hours();
        $this->release();

        self::assertNotNull($this->process($capped)->polydock_app_instance_id);
        self::assertSame(RegistrationHoldReason::LOOKALIKE, $repeat->refresh()->held_reason);
        self::assertTrue($repeat->isHeld());
    }

    public function test_the_oldest_waiting_signup_gets_the_free_slot(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $this->signUp('alpha@example.com');
        $older = $this->signUp('bravo@example.com');
        $newer = $this->signUp('charlie@example.com');

        $this->travel(25)->hours();

        // Neither a newer waiting signup nor a brand new one may jump the queue.
        self::assertTrue($this->process($newer)->isHeld());
        self::assertTrue($this->signUp('delta@example.com')->isHeld());

        $this->release();

        self::assertFalse($older->refresh()->isHeld());
        self::assertTrue($newer->refresh()->isHeld());
    }

    public function test_a_full_integration_does_not_block_other_waiting_signups(): void
    {
        $full = $this->token(1);
        $this->signUp('alpha@example.com', tokenId: $full);
        $blocked = $this->signUp('bravo@example.com', tokenId: $full);

        $other = $this->token(1);
        $this->signUp('charlie@example.com', tokenId: $other);
        $waiting = $this->signUp('delta@example.com', tokenId: $other);
        PersonalAccessToken::query()->whereKey($other)->update(['daily_registration_cap' => 5]);

        $this->release();

        self::assertTrue($blocked->refresh()->isHeld());
        self::assertFalse($waiting->refresh()->isHeld());
    }

    public function test_a_duplicate_job_does_not_create_a_second_instance(): void
    {
        $registration = $this->signUp('alpha@example.com');
        $this->process($registration);

        self::assertSame(1, PolydockAppInstance::count());
    }

    public function test_only_one_worker_processes_a_signup_at_a_time(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $this->signUp('alpha@example.com');
        $registration = $this->signUp('bravo@example.com');
        resolve(RegistrationGate::class)->approve($registration);

        $lock = Cache::lock('process-registration:'.$registration->id, 60);
        $lock->get();
        self::assertNull($this->process($registration)->polydock_app_instance_id);

        $lock->release();
        self::assertNotNull($this->process($registration)->polydock_app_instance_id);
    }

    public function test_an_interrupted_signup_is_finished_later_with_the_same_instance(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $registration = $this->signUp('alpha@example.com');
        $instance = PolydockAppInstance::query()->sole();
        $this->interrupt($registration);

        $this->travel(11)->minutes();
        $this->release();
        Queue::assertPushed(ProcessUserRemoteRegistration::class, 1);

        self::assertSame($instance->id, $this->process($registration)->polydock_app_instance_id);
        self::assertSame(1, PolydockAppInstance::count());
        Queue::assertPushed(PreCreateJob::class, 1);
    }

    public function test_an_interrupted_signup_completes_when_its_instance_is_already_ready(): void
    {
        Mail::fake();
        $registration = $this->signUp('alpha@example.com');
        $this->interrupt($registration);
        $instance = PolydockAppInstance::query()->sole();
        $instance->storeKeyValue('lagoon-generate-app-admin-username', 'trial-admin');
        PolydockAppInstance::query()->update(['status' => PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED]);

        self::assertSame(UserRemoteRegistrationStatusEnum::SUCCESS, $this->process($registration)->status);
        self::assertSame('trial-admin', $registration->result_data['app_admin_username'] ?? null);

        // The regular ready event arriving at the same moment must not mail again.
        $instance->refresh();
        event(new PolydockAppInstanceStatusChanged($instance, PolydockAppInstanceStatus::POLYDOCK_CLAIM_COMPLETED));
        Mail::assertQueued(AppInstanceReadyMail::class, 1);
    }

    /**
     * As if the worker had died after allocating the instance, before linking it.
     */
    private function interrupt(UserRemoteRegistration $registration): void
    {
        $registration->forceFill([
            'polydock_app_instance_id' => null,
            'status' => UserRemoteRegistrationStatusEnum::PENDING,
        ])->saveQuietly();
    }

    public function test_slack_is_alerted_once_per_flood(): void
    {
        config([
            'polydock.registration.daily_cap' => 1,
            'slack-alerts.webhook_urls.default' => 'https://hooks.slack.test/x',
        ]);

        foreach (['alpha', 'bravo', 'charlie', 'delta'] as $name) {
            $this->signUp("{$name}@example.com");
        }

        Queue::assertPushed(SendToSlackChannelJob::class, 1);
    }

    public function test_an_admin_can_approve_past_the_cap_or_reject(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $this->signUp('alpha@example.com');
        $approved = $this->signUp('bravo@example.com');
        $rejected = $this->signUp('charlie@example.com');

        $this->actingAsAdmin();

        Livewire::test(ListUserRemoteRegistrations::class)
            ->filterTable('held')
            ->assertCanSeeTableRecords([$approved, $rejected])
            ->callTableAction('approve', $approved)
            ->callTableAction('reject', $rejected);

        self::assertNotNull($this->process($approved)->polydock_app_instance_id);
        self::assertSame(UserRemoteRegistrationStatusEnum::FAILED, $rejected->refresh()->status);
        self::assertNull($this->process($rejected)->polydock_app_instance_id);
    }

    public function test_only_a_real_approval_skips_the_caps(): void
    {
        config(['polydock.registration.daily_cap' => 1]);
        $this->signUp('alpha@example.com');

        // request_data is caller-controlled, so its admin_created flag proves nothing.
        $spoofed = $this->signUp('bravo@example.com');
        $spoofed->request_data = [...$spoofed->request_data, 'admin_created' => true];
        $spoofed->save();

        self::assertTrue($this->process($spoofed)->isHeld());

        $spoofed->approved_at = now();
        $spoofed->save();

        self::assertFalse($this->process($spoofed)->isHeld());
    }

    public function test_an_admin_can_set_the_caps_of_a_token(): void
    {
        $token = PersonalAccessToken::query()->findOrFail($this->token(null));
        $this->actingAsAdmin();

        Livewire::test(ListApiTokens::class)
            ->callTableAction('registrationCaps', $token, ['daily_registration_cap' => 3, 'weekly_registration_cap' => 9])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $token->id,
            'daily_registration_cap' => 3,
            'weekly_registration_cap' => 9,
        ]);
    }

    private function release(): void
    {
        Queue::fake();
        Artisan::call('polydock:release-held-registrations');
    }

    private function token(?int $dailyCap): int
    {
        $token = User::factory()->create()->createToken('partner', ['registrations.create'])->accessToken;
        $token->forceFill(['daily_registration_cap' => $dailyCap])->save();

        return $token->id;
    }

    private function actingAsAdmin(): void
    {
        $this->seed(SuperAdminRoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $admin->saveAppAuthenticationSecret('test-secret');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
