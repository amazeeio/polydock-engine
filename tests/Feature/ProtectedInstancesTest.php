<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Admin\Resources\PolydockAppInstanceResource\Pages\ListPolydockAppInstances;
use App\Filament\Admin\Resources\PolydockAppInstanceResource\Pages\ViewPolydockAppInstance;
use App\Filament\Admin\Resources\UserGroupResource\Pages\EditUserGroup;
use App\Filament\Admin\Resources\UserGroupResource\Pages\ListUserGroups;
use App\Filament\Admin\Resources\UserGroupResource\RelationManagers\AppInstancesRelationManager;
use App\Jobs\ProcessPolydockAppInstanceJobs\Purge\ProcessProjectPurgeJob;
use App\Jobs\ProcessPolydockAppInstanceJobs\Remove\RemoveJob;
use App\Jobs\ProcessPolydockAppInstanceJobs\Trial\ProcessTrialCompleteStageRemovalJob;
use App\Models\PolydockAppInstance;
use App\Models\PolydockStore;
use App\Models\PolydockStoreApp;
use App\Models\User;
use App\Models\UserGroup;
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
use Spatie\Permission\Models\Permission;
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

    private function loginAsSuperAdmin(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_only_super_admins_can_remove_protection(): void
    {
        $editor = User::factory()->create();
        foreach (['access_admin_panel', 'view_any_polydock_app_instance', 'update_polydock_app_instance'] as $permission) {
            $editor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($editor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListPolydockAppInstances::class)
            ->assertTableBulkActionVisible('protect')
            ->assertTableBulkActionHidden('unprotect');
    }

    public function test_buttons_that_would_change_a_protected_instance_are_hidden(): void
    {
        $this->loginAsSuperAdmin();
        $buttons = [
            'trigger_deploy' => PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED,
            'rerun_claim_hook' => PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED,
            'delete_instance' => PolydockAppInstanceStatus::RUNNING_HEALTHY_CLAIMED,
            'retry_failed_instance' => PolydockAppInstanceStatus::DEPLOY_FAILED,
            'force_full_delete' => PolydockAppInstanceStatus::REMOVED,
            'retry_purge' => PolydockAppInstanceStatus::PURGE_FAILED,
        ];

        foreach ($buttons as $button => $status) {
            foreach ([true, false] as $protected) {
                $instance = $this->makeInstance($protected, $status);
                $instance->data = [...(array) $instance->data, 'lagoon-claim-script' => '/app/claim.sh'];
                $instance->saveQuietly();
                $page = Livewire::test(ViewPolydockAppInstance::class, ['record' => $instance->getRouteKey()]);
                $protected ? $page->assertActionHidden($button) : $page->assertActionVisible($button);
            }
        }
    }

    public function test_a_protected_instance_and_its_group_cannot_be_deleted(): void
    {
        $this->loginAsSuperAdmin();
        $group = UserGroup::factory()->create();
        [$held, $free] = [$this->makeInstance(true), $this->makeInstance(false)];
        foreach ([$held, $free] as $instance) {
            $instance->user_group_id = $group->id;
            $instance->saveQuietly();
        }

        Livewire::test(AppInstancesRelationManager::class, ['ownerRecord' => $group, 'pageClass' => EditUserGroup::class])
            ->assertTableActionHidden('delete', $held)
            ->assertTableActionVisible('delete', $free)
            ->callTableBulkAction('delete', [$held, $free]);
        self::assertNotSoftDeleted($held);
        self::assertSoftDeleted($free);

        Livewire::test(EditUserGroup::class, ['record' => $group->getRouteKey()])->assertActionHidden('delete');
        Livewire::test(ListUserGroups::class)->callTableBulkAction('delete', [$group]);
        self::assertSame($group->id, $held->refresh()->user_group_id);

        $held->setProtected(false);
        self::assertTrue($group->delete());
    }

    public function test_a_protected_spare_instance_is_not_counted_or_handed_out(): void
    {
        $spare = $this->makeInstance(true, PolydockAppInstanceStatus::RUNNING_HEALTHY_UNCLAIMED);
        $group = UserGroup::factory()->create();
        self::assertSame(0, $spare->storeApp->unallocated_instances_count);

        $given = UserGroup::getNewAppInstanceForThisAppForThisGroup($spare->storeApp, $group);

        self::assertNotSame($spare->id, $given->id);
        self::assertNull($spare->refresh()->user_group_id);

        $spare->is_protected = false;
        $spare->save();
        self::assertSame($spare->id, UserGroup::getNewAppInstanceForThisAppForThisGroup($spare->storeApp, $group)->id);
    }

    public function test_admins_can_protect_and_unprotect_selected_instances(): void
    {
        $this->loginAsSuperAdmin();
        [$picked, $other] = [$this->makeInstance(false), $this->makeInstance(false)];

        Livewire::test(ListPolydockAppInstances::class)->callTableBulkAction('protect', [$picked]);
        self::assertTrue($picked->refresh()->is_protected);
        self::assertFalse($other->refresh()->is_protected);

        Livewire::test(ListPolydockAppInstances::class)->callTableBulkAction('unprotect', [$picked]);
        self::assertFalse($picked->refresh()->is_protected);
    }

    public function test_instances_can_be_filtered_by_creation_time(): void
    {
        $this->loginAsSuperAdmin();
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

    public function test_a_copy_loaded_before_the_protection_cannot_be_removed(): void
    {
        $stale = $this->makeInstance(false);
        PolydockAppInstance::findOrFail($stale->id)->setProtected(true);

        $this->expectException(ConflictHttpException::class);
        $stale->setStatus(PolydockAppInstanceStatus::PENDING_PRE_REMOVE)->save();
    }

    public function test_removing_protection_queues_waiting_work_and_keeps_the_failure_age(): void
    {
        $purge = $this->makeInstance(true, PolydockAppInstanceStatus::PENDING_PURGE);
        $failed = $this->makeInstance(true, PolydockAppInstanceStatus::POLYDOCK_CLAIM_FAILED);
        $age = $failed->refresh()->updated_at;

        $purge->setProtected(false);
        $failed->setProtected(false);

        Queue::assertPushed(ProcessProjectPurgeJob::class, 1);
        self::assertEquals($age, $failed->refresh()->updated_at);
        self::assertFalse($failed->is_protected);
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
        $instance->deleteQuietly();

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
