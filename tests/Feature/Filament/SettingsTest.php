<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Filament\Admin\Pages\Settings;
use App\Models\RegistrationLimits;
use App\Models\User;
use App\Models\UserRemoteRegistration;
use App\Services\RegistrationGate;
use Database\Seeders\SuperAdminRoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config([
            'polydock.registration.daily_cap' => 1,
            'polydock.registration.weekly_cap' => 0,
            'polydock.registration.lookalike_days' => 0,
        ]);
        $this->seed(SuperAdminRoleSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_saved_limits_apply_to_the_next_signup(): void
    {
        $this->actingAsAdmin();
        self::assertFalse($this->signUp('alpha')->isHeld());
        self::assertTrue($this->signUp('bravo')->isHeld());

        Livewire::test(Settings::class)
            ->assertSee('If empty: 1, from POLYDOCK_REGISTRATION_DAILY_CAP')
            ->assertSee('Created in the last 24 hours: 1')
            ->assertSee('Held signups: 1')
            ->fillForm(['daily_cap' => 5])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertFalse($this->signUp('charlie')->isHeld());
        $this->assertDatabaseHas('activity_log', ['description' => 'System-wide signup limits changed (admin UI)']);
    }

    public function test_zero_is_unlimited_and_empty_goes_back_to_the_default(): void
    {
        $this->actingAsAdmin();
        $page = Livewire::test(Settings::class);

        $page->fillForm(['daily_cap' => 0])->call('save')->assertHasNoFormErrors();
        self::assertSame(0, RegistrationLimits::current()->effective('daily_cap'));

        $page->fillForm(['daily_cap' => null])->call('save')->assertHasNoFormErrors();
        self::assertSame(1, RegistrationLimits::current()->effective('daily_cap'));
        $this->assertDatabaseCount('registration_limits', 1);
    }

    public function test_the_repeat_check_can_be_turned_on(): void
    {
        $this->actingAsAdmin();
        Livewire::test(Settings::class)
            ->fillForm(['daily_cap' => 0, 'lookalike_days' => 7])
            ->call('save')
            ->assertHasNoFormErrors();

        self::assertFalse($this->signUp('marta.kowal1')->isHeld());
        self::assertTrue($this->signUp('marta.kowal2')->isHeld());
    }

    public function test_a_pause_holds_every_signup_until_it_is_lifted(): void
    {
        config(['polydock.registration.daily_cap' => 2]);
        $this->actingAsAdmin();
        $page = Livewire::test(Settings::class);
        $page->fillForm(['signups_paused' => true])->call('save')->assertHasNoFormErrors();

        [$first, $second, $approved] = [$this->signUp('alpha'), $this->signUp('bravo'), $this->signUp('charlie')];
        self::assertSame(RegistrationHoldReason::PAUSED, $first->held_reason);

        $gate = resolve(RegistrationGate::class);
        $gate->approve($approved);
        self::assertTrue($gate->admit($approved));
        Artisan::call('polydock:release-held-registrations');
        self::assertTrue($first->refresh()->isHeld());

        $page->fillForm(['signups_paused' => false])->call('save')->assertHasNoFormErrors();
        // One slot is left, and it belongs to the signup that waited longest.
        self::assertTrue($this->signUp('delta')->isHeld());
        Artisan::call('polydock:release-held-registrations');
        self::assertFalse($first->refresh()->isHeld());
        self::assertTrue($second->refresh()->isHeld());
    }

    public function test_environment_settings_are_shown_but_secrets_are_not(): void
    {
        config([
            'polydock.cleanup.purge_max_per_run' => 0,
            'polydock.registration.require_token' => false,
            'polydock.health_token' => 'very-secret-token',
            'slack-alerts.webhook_urls.default' => null,
        ]);
        $this->actingAsAdmin();

        $text = (string) preg_replace('/\s+/', ' ', strip_tags(Livewire::test(Settings::class)->html()));

        self::assertStringContainsString('API signups need a token Off POLYDOCK_REGISTER_REQUIRE_TOKEN', $text);
        self::assertStringContainsString('Projects purged per run 0 POLYDOCK_PURGE_MAX_PER_RUN', $text);
        self::assertStringContainsString('Slack alerts Not set SLACK_ALERT_WEBHOOK', $text);
        self::assertStringNotContainsString('very-secret-token', $text);
    }

    public function test_negative_limits_are_rejected(): void
    {
        $this->actingAsAdmin();

        Livewire::test(Settings::class)
            ->fillForm(['weekly_cap' => -1])
            ->call('save')
            ->assertHasFormErrors(['weekly_cap']);

        $this->assertDatabaseCount('registration_limits', 0);
    }

    public function test_only_super_admins_can_open_the_page(): void
    {
        $this->actingAs(User::factory()->create());

        self::assertFalse(Settings::canAccess());
        $this->get(Settings::getUrl())->assertForbidden();
    }

    private function signUp(string $name): UserRemoteRegistration
    {
        $registration = UserRemoteRegistration::create([
            'email' => "{$name}@example.com",
            'status' => UserRemoteRegistrationStatusEnum::PENDING,
            'request_data' => ['email' => "{$name}@example.com"],
        ]);
        resolve(RegistrationGate::class)->admit($registration);

        return $registration->refresh();
    }

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
    }
}
