<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Resources\PolydockAppInstanceResource\Pages\ListPolydockAppInstances;
use App\Jobs\ProcessPolydockAppInstanceJobs\Remove\RemoveJob;
use App\Jobs\ProcessPolydockAppInstanceJobs\Trial\ProcessTrialCompleteStageRemovalJob;
use App\Models\PolydockAppInstance;
use App\Models\PolydockStore;
use App\Models\PolydockStoreApp;
use App\Models\User;
use App\Polydock\Clients\Lagoon\Client;
use App\Polydock\Core\Enums\PolydockAppInstanceStatus;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\Skip;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ProtectedInstancesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function makeInstance(bool $protected, PolydockAppInstanceStatus $status = PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED): PolydockAppInstance
    {
        $instance = new PolydockAppInstance;
        $instance->polydock_store_app_id = PolydockStoreApp::factory()->create([
            'polydock_store_id' => PolydockStore::factory()->create()->id,
        ])->id;
        $instance->uuid = fake()->uuid();
        $instance->name = 'project-'.uniqid();
        $instance->app_type = 'test-app';
        $instance->status = $status;
        $instance->is_trial = true;
        $instance->trial_ends_at = now()->subDay();
        $instance->data = ['lagoon-project-name' => $instance->name, 'lagoon-project-id' => 4321];
        $instance->is_protected = $protected;
        $instance->updated_at = now()->subMonth();
        $instance->saveQuietly();

        return $instance;
    }

    public function test_admins_can_protect_and_unprotect_selected_instances(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        [$picked, $other] = [$this->makeInstance(false), $this->makeInstance(false)];

        Livewire::test(ListPolydockAppInstances::class)->callTableBulkAction('protect', [$picked]);
        self::assertTrue($picked->refresh()->is_protected);
        self::assertFalse($other->refresh()->is_protected);

        Livewire::test(ListPolydockAppInstances::class)->callTableBulkAction('unprotect', [$picked]);
        self::assertFalse($picked->refresh()->is_protected);
    }

    public function test_instances_can_be_filtered_by_creation_time(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $old = $this->makeInstance(false);
        $this->travel(2)->days();
        $new = $this->makeInstance(false);

        Livewire::test(ListPolydockAppInstances::class)
            ->filterTable('created_at', ['created_from' => now()->subDay()->toDateTimeString()])
            ->assertCanSeeTableRecords([$new])
            ->assertCanNotSeeTableRecords([$old]);
    }

    public function test_scheduled_commands_leave_protected_instances_alone(): void
    {
        config([
            'polydock.max_per_run_dispatch_trial_complete_stage_removal' => null,
            'polydock.cleanup.failed_sweep_max_per_run' => 25,
            'polydock.cleanup.purge_max_per_run' => 25,
            'polydock.cleanup.purge_max_poll_attempts' => 144,
        ]);
        $statuses = [
            PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED,
            PolydockAppInstanceStatus::POLYDOCK_CLAIM_FAILED,
            PolydockAppInstanceStatus::REMOVED,
        ];
        $held = $free = [];
        foreach ($statuses as $status) {
            $held[] = $this->makeInstance(true, $status);
            $free[] = $this->makeInstance(false, $status);
        }
        foreach ([$held[2], $free[2]] as $removed) {
            $removed->force_purge_requested_at = now();
            $removed->saveQuietly();
        }

        self::assertSame(0, Artisan::call('polydock:dispatch-trial-complete-stage-removal'));
        self::assertSame(0, Artisan::call('polydock:remove-stale-failed-instances'));
        self::assertSame(0, Artisan::call('polydock:dispatch-project-purge'));

        Queue::assertPushed(ProcessTrialCompleteStageRemovalJob::class, 1);
        foreach ($statuses as $i => $status) {
            self::assertSame($status, $held[$i]->refresh()->status);
        }
        self::assertSame(PolydockAppInstanceStatus::PENDING_PRE_REMOVE, $free[1]->refresh()->status);
        self::assertSame(PolydockAppInstanceStatus::PENDING_PURGE, $free[2]->refresh()->status, $free[2]->refresh()->status_message ?? '');
    }

    #[DataProvider('blockedStatuses')]
    public function test_a_protected_instance_cannot_start_removal_purge_or_deploy(PolydockAppInstanceStatus $status): void
    {
        $this->makeInstance(false)->setStatus($status)->save();
        $instance = $this->makeInstance(true);

        try {
            $instance->setStatus($status)->save();
            self::fail('The change was saved.');
        } catch (ConflictHttpException) {
            self::assertSame(PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED, $instance->refresh()->status);
        }
    }

    /**
     * @return array<string, array{PolydockAppInstanceStatus}>
     */
    public static function blockedStatuses(): array
    {
        return [
            'remove' => [PolydockAppInstanceStatus::PENDING_PRE_REMOVE],
            'removed' => [PolydockAppInstanceStatus::REMOVED],
            'purge' => [PolydockAppInstanceStatus::PENDING_PURGE],
            'deploy' => [PolydockAppInstanceStatus::PENDING_DEPLOY],
        ];
    }

    public function test_jobs_queued_earlier_are_skipped(): void
    {
        $runs = function (PolydockAppInstance $instance): bool {
            $ran = false;
            $skip = new RemoveJob($instance->id)->middleware()[0];
            self::assertInstanceOf(Skip::class, $skip);
            $skip->handle(new \stdClass, function () use (&$ran): void {
                $ran = true;
            });

            return $ran;
        };

        self::assertFalse($runs($this->makeInstance(true)));
        self::assertTrue($runs($this->makeInstance(false)));
    }

    /**
     * @param  Closure(Client, string): mixed  $change
     */
    #[DataProvider('lagoonChanges')]
    public function test_the_lagoon_client_refuses_to_change_a_protected_project(Closure $change): void
    {
        $instance = $this->makeInstance(true);
        $instance->delete();

        $this->expectException(ConflictHttpException::class);
        $change(new Client(['ssh_private_key_file' => __FILE__]), $instance->name);
    }

    /**
     * @return array<string, array{Closure(Client, string): mixed}>
     */
    public static function lagoonChanges(): array
    {
        return [
            'delete environment' => [fn (Client $c, string $p): array => $c->deleteProjectEnvironmentByName($p, 'main')],
            'delete project' => [fn (Client $c, string $p): array => $c->deleteProjectByName($p)],
            'deploy' => [fn (Client $c, string $p): array => $c->deployProjectEnvironmentByName($p, 'main')],
            'bulk deploy' => [fn (Client $c, string $p): array => $c->bulkDeployEnvironments([['project' => 'other', 'name' => 'main'], ['project' => $p, 'name' => 'main']])],
            'run a command' => [fn (Client $c, string $p): array => $c->executeCommandOnProjectEnvironment($p, 'main', 'true')],
            'set variable' => [fn (Client $c, string $p): array => $c->addOrUpdateScopedVariableForProject($p, 'K', 'v', 'runtime')],
            'delete variable' => [fn (Client $c, string $p): array => $c->deleteProjectVariableByName($p, 'K')],
            'metadata by name' => [fn (Client $c, string $p): array => $c->updateProjectMetadata($p, 'k', 'v')],
            'metadata by id' => [fn (Client $c, string $p): array => $c->updateProjectMetadata(4321, 'k', 'v')],
            'add group' => [fn (Client $c, string $p): array => $c->addGroupToProject('g', $p)],
            'remove user' => [fn (Client $c, string $p): array => $c->removeUserFromGroup('project-'.$p, 'a@example.com')],
            'add key' => [fn (Client $c, string $p): array => $c->addOrganizationKeyToProject(1, $p)],
        ];
    }

    public function test_banning_stops_before_changing_anything(): void
    {
        $instance = $this->makeInstance(true);
        $instance->storeKeyValue('user-email', 'someone@banned.example');
        $instance->saveQuietly();

        self::assertSame(1, Artisan::call('polydock:ban', ['patterns' => ['*@banned.example'], '--force' => true]));

        $this->assertDatabaseCount('polydock_banned_patterns', 0);
        self::assertSame(PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED, $instance->refresh()->status);
    }
}
