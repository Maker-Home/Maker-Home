<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\GrantType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\GrantUses;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\ResponseWriter;
use App\Support\Api\VisibleClasses;
use App\Support\Contract\ShownWith;
use App\Support\Permissions\GrantRef;
use App\Support\PublicIdGenerator;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\MemoryLogger;

/**
 * When a given role was last used (docs/design.md PRM-8): each yes the permission function gives because
 * of a role stamps that holding, at most once an hour, and the answers that carry `lastUsedAt` read it. A
 * field shown with a permission stamps the role that gives it, unless it is declared no use.
 */
final class RoleUsesTest extends PermissionsTestCase
{
    public function test_a_yes_a_role_gives_stamps_its_holding_once_an_hour_and_the_list_of_given_roles_reads_it(): void
    {
        $holder = $this->person();
        $viewing = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $unused = $this->grantRoleTo($holder, $this->role([Permission::EventsSessionView]));
        $start = now()->utc()->startOfSecond();
        $this->travelTo($start);
        $authorizer = $this->app->make(Authorizer::class);

        $this->assertTrue($authorizer->checkOperation($this->callerOf($holder), Permission::MembersPersonListView));
        $this->travelTo($start->copy()->addMinutes(59));
        $this->assertTrue($authorizer->checkOperation($this->callerOf($holder), Permission::MembersPersonListView));
        $this->assertSame($start->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($viewing), 'Within the hour the stamp stands.');
        $this->travelTo($start->copy()->addMinutes(61));
        $this->assertTrue($authorizer->checkAllRecords($this->callerOf($holder), Permission::MembersPersonListView));

        $this->assertSame($start->copy()->addMinutes(61)->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($viewing));
        $this->assertNull($this->lastUsed($unused), 'A role that allowed nothing has no stamp.');
        $this->assertSame(1, DB::table('role_grant_uses')->where('role_grant_id', $viewing->id)->count());
    }

    public function test_a_new_process_within_the_hour_leaves_the_stamp_and_one_past_the_hour_moves_it(): void
    {
        $holder = $this->person();
        $role = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $grant = $this->grantRoleTo($holder, $role);
        $start = now()->utc()->startOfSecond();
        $this->travelTo($start);
        $this->freshUses()->stamp($holder->publicId(), [GrantRef::roleGrant($grant->id)]);

        $this->travelTo($start->copy()->addMinutes(59));
        $this->freshUses()->stamp($holder->publicId(), [GrantRef::roleGrant($grant->id)]);
        $this->assertSame($start->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($grant), 'A process that never stamped it still leaves a stamp under an hour old.');

        $this->travelTo($start->copy()->addMinutes(61));
        $this->freshUses()->stamp($holder->publicId(), [GrantRef::roleGrant($grant->id)]);
        $this->assertSame($start->copy()->addMinutes(61)->format('Y-m-d\TH:i:s\Z'), $this->lastUsed($grant));
    }

    public function test_with_the_table_missing_a_stamp_and_a_read_inside_a_transaction_give_way_and_the_transaction_still_commits(): void
    {
        AuditTestTables::ensure();
        $holder = $this->person();
        $role = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $grant = $this->grantRoleTo($holder, $role);
        $tag = $this->app->make(PublicIdGenerator::class)->next()->value;
        $aside = 'role_grant_uses_aside_'.strtolower($tag);
        $window = $this->app->make(MigrationWindow::class);
        $uses = $this->freshUses();

        try {
            // The stamp is written once the transaction commits, so the table is still missing then.
            $thing = $this->asSomeone(static fn (): AuditedThing => DB::transaction(static function () use ($window, $aside, $uses, $holder, $grant, $tag): AuditedThing {
                $window->during(static fn (): bool => DB::statement('ALTER TABLE role_grant_uses RENAME TO '.$aside));
                $uses->stamp($holder->publicId(), [GrantRef::roleGrant($grant->id)]);
                $read = $uses->lastUsedAt(GrantType::RoleGrant, [$grant->id]);
                $uses->carry($grant->id, $grant->id);
                $thing = Things::create(['name' => 'kept '.$tag, 'contact_email' => 'kept-'.$tag.'@example.org', 'secret_hash' => 'hash-'.$tag]);
                self::assertSame([], $read);

                return $thing;
            }));
        } finally {
            $window->during(static fn (): bool => DB::statement('ALTER TABLE IF EXISTS '.$aside.' RENAME TO role_grant_uses'));
        }

        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->count());
        $uses->stamp($holder->publicId(), [GrantRef::roleGrant($grant->id)]);
        $this->assertSame([], $uses->lastUsedAt(GrantType::RoleGrant, [$grant->id]), 'Once missing, this process asks no more.');
        $this->assertNull($this->lastUsed($grant));
    }

    public function test_a_yes_inside_a_transaction_is_stamped_once_it_commits_and_never_where_it_is_rolled_back(): void
    {
        $holder = $this->person();
        $grant = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $caller = $this->callerOf($holder);
        $authorizer = $this->app->make(Authorizer::class);

        try {
            DB::transaction(static function () use ($authorizer, $caller): never {
                self::assertTrue($authorizer->checkOperation($caller, Permission::MembersPersonListView));

                throw new \RuntimeException('The call failed after it was let in.');
            });
        } catch (\RuntimeException) {
        }
        $this->assertNull($this->lastUsed($grant), 'A call rolled back stamps nothing.');

        DB::transaction(function () use ($authorizer, $caller, $grant): void {
            self::assertTrue($authorizer->checkOperation($caller, Permission::MembersPersonListView));
            $this->assertSame(0, DB::table('role_grant_uses')->where('role_grant_id', $grant->id)->count(), 'Nothing is written while the call is open.');
        });
        $this->assertNotNull($this->lastUsed($grant), 'A call that commits is stamped, though this process asked within the hour.');
    }

    public function test_a_stamp_that_fails_after_the_commit_leaves_the_call_as_it_was_and_what_waits_behind_it_runs(): void
    {
        $holder = $this->person();
        $log = new MemoryLogger;
        $uses = $this->freshUses($log);
        $ranBehind = false;

        // A holding of no record: its stamp fails at the database once the transaction has committed.
        $answered = DB::transaction(static function () use ($uses, $holder, &$ranBehind): string {
            $uses->stamp($holder->publicId(), [GrantRef::certificationHolding(PHP_INT_MAX)]);
            DB::afterCommit(static function () use (&$ranBehind): void {
                $ranBehind = true;
            });

            return 'answered';
        });

        $this->assertSame('answered', $answered);
        $this->assertTrue($ranBehind, 'What waits for the commit behind the stamp still runs.');
        $this->assertTrue($log->has('warning', 'When a role or certification was last used could not be written'));
    }

    public function test_a_call_the_operation_s_permission_lets_in_is_stamped_though_its_input_is_then_refused(): void
    {
        $holder = $this->person();
        $grant = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));

        // The operation's permission is asked before its transaction opens: the role let the call in.
        $this->callOperation('GET', '/api/v1/people?limit=0', headers: $this->signedIn($holder))->assertStatus(400);

        $this->assertNotNull($this->lastUsed($grant));
    }

    public function test_a_yes_a_relationship_gives_and_a_refusal_stamp_nothing(): void
    {
        $holder = $this->person();
        $grant = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $authorizer = $this->app->make(Authorizer::class);

        $this->assertTrue($authorizer->checkOperation($this->callerOf($holder), Permission::MembersSignInMineView));
        $this->assertNotTrue($authorizer->checkOperation($this->callerOf($holder), Permission::SystemGlobalAdmin));

        $this->assertNull($this->lastUsed($grant));
    }

    public function test_asking_what_a_caller_may_see_and_reading_one_s_own_permissions_stamp_nothing_and_a_field_shown_of_another_stamps_its_role(): void
    {
        $holder = $this->person();
        $members = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $system = $this->grantRoleTo($holder, $this->role([Permission::SystemRoleView]));
        $other = $this->person();
        $this->grantRoleTo($other, $this->role());
        $authorizer = $this->app->make(Authorizer::class);
        $as = $this->signedIn($holder);

        $this->assertContains(VisibilityClass::Profile, $authorizer->visibleClasses($this->callerOf($holder), $other->publicId()));
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/permissions', headers: $as)->assertStatus(200);
        $this->assertNull($this->lastUsed($members), 'Asking which fields may be seen, and reading one\'s own permissions, is no use of a role.');
        // The read of a person asks its permission of the role before the relationship, so the record is read last.
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $as)->assertStatus(200)->assertJsonCount(2, 'roles');

        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $as)->assertStatus(200)->assertJsonPath('roles.0.person.id', $other->public_id);

        $this->assertNotNull($this->lastUsed($members), 'The name of another person left in an answer by the role.');
        $this->assertNotNull($this->lastUsed($system));
    }

    public function test_a_field_shown_with_a_permission_stamps_its_role_and_one_declared_no_use_stamps_nothing(): void
    {
        $authorizer = $this->app->make(Authorizer::class);
        $counted = new readonly class('Counted')
        {
            /**
             * @param  string  $note  Shown to a caller who lists people.
             */
            public function __construct(#[ShownWith(Permission::MembersPersonListView)] public string $note) {}
        };
        $notCounted = new readonly class('Not counted')
        {
            /**
             * @param  string  $note  Shown to a caller who lists people, whose use is stamped elsewhere.
             */
            public function __construct(#[ShownWith(Permission::MembersPersonListView, countsAsUse: false)] public string $note) {}
        };
        $stamped = $this->person();
        $stampedGrant = $this->grantRoleTo($stamped, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $unstamped = $this->person();
        $unstampedGrant = $this->grantRoleTo($unstamped, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));

        $this->assertSame(['note' => 'Counted'], (new ResponseWriter($authorizer))->fields($counted, $this->callerOf($stamped)));
        $this->assertSame(['note' => 'Not counted'], (new ResponseWriter($authorizer))->fields($notCounted, $this->callerOf($unstamped)));

        $this->assertNotNull($this->lastUsed($stampedGrant), 'A field only the permission shows is a use of the role that gives it.');
        $this->assertNull($this->lastUsed($unstampedGrant), 'A field declared no use is given without stamping the role.');
    }

    public function test_a_permission_answered_without_a_stamp_still_stamps_where_a_later_field_counts_as_a_use(): void
    {
        $authorizer = $this->app->make(Authorizer::class);
        $both = new readonly class('Not counted', 'Counted')
        {
            /**
             * @param  string  $first  Shown to a caller who lists people, whose use is stamped elsewhere.
             * @param  string  $second  Shown to a caller who lists people, a use of the role.
             */
            public function __construct(
                #[ShownWith(Permission::MembersPersonListView, countsAsUse: false)] public string $first,
                #[ShownWith(Permission::MembersPersonListView)] public string $second,
            ) {}
        };
        $holder = $this->person();
        $grant = $this->grantRoleTo($holder, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $caller = $this->callerOf($holder);
        $seen = $this->app->make(VisibleClasses::class);

        $this->assertSame(['first' => 'Not counted', 'second' => 'Counted'], (new ResponseWriter($authorizer, seen: $seen))->fields($both, $caller));

        $this->assertNotNull($this->lastUsed($grant), 'The answer kept without a stamp does not serve the question that stamps.');
    }

    /**
     * A use stamp as a new process has it: nothing remembered of what this one stamped.
     *
     * @param  ?LoggerInterface  $log  Where it logs; null for the application's log.
     */
    private function freshUses(?LoggerInterface $log = null): GrantUses
    {
        return new GrantUses(
            $this->app->make(WorkingStore::class),
            $this->app->make(ClockInterface::class),
            $this->app->make(ConnectionResolverInterface::class),
            $this->app->make(AfterTransactions::class),
            $log ?? $this->app->make(LoggerInterface::class),
        );
    }

    /**
     * When a holding was last used, as the list of given roles answers it to an admin.
     *
     * @param  RoleGrant  $grant  The holding.
     */
    private function lastUsed(RoleGrant $grant): ?string
    {
        $role = $this->stored(Role::class)->whereKey($grant->role_id)->value('public_id');
        $response = $this->callOperation('GET', '/api/v1/roleGrants?roleId='.$role, headers: $this->signedIn($this->admin()))->assertStatus(200);
        $this->assertSame([$grant->public_id], $response->json('items.*.id'));
        $lastUsed = $response->json('items.0.lastUsedAt');

        return is_string($lastUsed) ? $lastUsed : null;
    }
}
