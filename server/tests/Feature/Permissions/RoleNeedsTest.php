<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\GrantsCache;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Jobs\Permissions\AnnounceStoppedSystemAdmins;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\HolderOfCertificationMoment;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Notifications\NotificationRoles;
use App\Services\Permissions\NeededCertificationStoppedReceivers;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleNeeds;
use App\Services\Permissions\RoleNotices;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;

/**
 * A role that needs certifications (docs/design.md PRM-7, CERT-6, CERT-8, CERT-9): a holding of it counts
 * only while each certification it needs counts for its holder, current or due for renewal, and stops at
 * the next call once one is expired, lapsed or revoked, and counts again on renewal; every reader of who
 * holds a role follows, with nothing stored; a role that carries the global admin permission keeps working
 * and the board and the other system admins are told at once and once a day; the holder is told why
 * they are refused and that their role stops.
 */
final class RoleNeedsTest extends RoleNeedsTestCase
{
    public function test_a_holding_stops_at_the_next_call_once_a_needed_certification_expires_counts_while_due_and_again_on_renewal(): void
    {
        $start = now()->toImmutable();
        [$holder] = $this->signedIn();
        $needed = $this->expiring();
        $this->grantRoleTo($holder, $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]));

        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Never held, it does not count.');
        $this->grantTo($holder, $needed);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Current counts.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Due for renewal counts.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'Expired, it stops at the next call.');
        $this->grantTo($holder, $needed);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($holder), Permission::MembersPersonListView), 'A renewal gives it again at the next call.');
        $this->assertSame(0, DB::table('role_grants')->where('person_id', $holder->id)->whereNotNull('ends_at')->count(), 'Nothing of the holding is written.');
    }

    public function test_a_lapsed_a_revoked_and_one_of_two_needed_certifications_stop_the_role_and_a_role_that_needs_nothing_is_untouched(): void
    {
        $start = now()->toImmutable();
        [$lapses] = $this->signedIn();
        [$revoked] = $this->signedIn();
        [$halfway] = $this->signedIn();
        [$plain] = $this->signedIn();
        $expiring = $this->expiring();
        $forever = $this->carrying([]);
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$expiring]);
        $both = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$expiring, $forever]);
        $this->grantRoleTo($lapses, $role);
        $this->grantRoleTo($revoked, $role);
        $this->grantRoleTo($halfway, $both);
        $this->grantRoleTo($plain, $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], []));
        $this->grantTo($lapses, $expiring);
        $this->grantTo($revoked, $expiring);
        $this->grantTo($halfway, $expiring);

        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($halfway), Permission::MembersPersonListView), 'Each certification it needs must count.');
        $this->grantTo($halfway, $forever);
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($halfway), Permission::MembersPersonListView));
        $this->revoke($this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->sole());
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($revoked), Permission::MembersPersonListView), 'A revocation stops it at the next call.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 1));
        $this->assertRefusedWith('permissionMissing', $this->getAuthorizer()->checkOperation($this->callerNow($lapses), Permission::MembersPersonListView), 'Lapsed, it does not count.');
        $this->assertTrue($this->getAuthorizer()->checkOperation($this->callerNow($plain), Permission::MembersPersonListView), 'A role that needs nothing is untouched.');
    }

    public function test_every_reader_of_who_holds_a_role_follows_a_needed_certification(): void
    {
        $start = now()->toImmutable();
        $holder = $this->people->person();
        $needed = $this->expiring();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $board = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->sole();
        $this->setNeeds($board, [$needed]);
        $this->grantRoleTo($holder, $role);
        $this->grantRoleTo($holder, $board);
        $this->grantTo($holder, $needed);
        $holdings = $this->app->make(RoleGrantReader::class);
        $sets = $this->app->make(PeopleSets::class);
        $choice = new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id);
        $notice = $this->entry(RoleNotices::NEEDED_CERTIFICATION_STOPPED);
        $readers = fn (): array => [
            'who holds a permission' => in_array($holder->id, array_map(static fn (PermissionHolderGrants $holding): int => $holding->person->id, $holdings->listHolders(Permission::MembersPersonListView)), true),
            'a people set of the role' => in_array($holder->id, array_map(static fn (Person $person): int => $person->id, $sets->people($choice)), true),
            'a people set at a moment' => $sets->contains($choice, $holder, now()->toImmutable()),
            'a notice\'s audience' => in_array($holder->id, array_map(static fn (Person $person): int => $person->id, $this->app->make(NotificationRoles::class)->holdersOf($notice)), true),
            'a task list\'s workers and a taker\'s item' => $holdings->queryWholeGrants()->where('person_id', $holder->id)->where('role_id', $role->id)->exists(),
            'what the person holds whole' => in_array($role->id, array_map(static fn (Role $held): int => $held->id, $holdings->of($holder->id)->listWholeRoles()), true),
        ];

        $this->assertSame(array_fill_keys(array_keys($readers()), true), $readers(), 'Each reader finds the holder while the certification counts.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->app->make(GrantsCache::class)->forget();
        $this->assertSame(array_fill_keys(array_keys($readers()), false), $readers(), 'Each reader leaves the holder out once it does not.');
        $this->assertTrue($holdings->inDate()->where('person_id', $holder->id)->where('role_id', $role->id)->exists(), 'The holding itself is untouched, for an admin to end.');
        // The board's role is shared with the other tests of the run, so what it needs is put back.
        $this->setNeeds($board, []);
    }

    public function test_a_key_whose_maker_held_the_permission_only_through_the_role_keeps_it_and_has_outlived_its_maker(): void
    {
        $made = $this->key([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $keys = $this->app->make(IntegrationKeyService::class);
        $this->assertContains(Permission::MembersPersonListView, $keys->listGrantedPermissions($made->key->publicId()));
        $role = $this->stored(Role::class)->whereKey($this->stored(RoleGrant::class)->where('person_id', $this->makerOf($made)->id)->sole()->role_id)->sole();

        $this->setNeeds($role, [$this->carrying([])]);
        $this->app->make(GrantsCache::class)->forget();

        $this->assertContains(Permission::MembersPersonListView, $keys->listGrantedPermissions($made->key->publicId()), 'The key keeps what it was given.');
        $this->assertTrue($keys->getStatus($made->key)->outlivesMaker, 'Its maker no longer holds it, so it is listed.');
    }

    public function test_a_personal_token_is_refused_with_the_words_that_name_the_certification_and_returns_on_renewal(): void
    {
        $start = now()->toImmutable();
        $holder = $this->people->person();
        $needed = $this->expiring();
        $this->grantRoleTo($holder, $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView], [$needed]));
        $this->grantTo($holder, $needed);
        $headers = $this->callers->withPersonalToken($holder)['headers'];
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $headers)->assertStatus(200);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $headers)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.permission', Permission::MembersPersonListView->value)
            ->assertJsonPath('error.message', "You can't do this while your {$needed->name} has expired. Renew it to carry on.");
        $this->grantTo($holder, $needed);
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $headers)->assertStatus(200);

        $this->revoke($this->stored(CertificationHolding::class)->where('person_id', $holder->id)->where('certification_id', $needed->id)->sole());
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $headers)->assertStatus(403)
            ->assertJsonPath('error.message', "You can't do this since your {$needed->name} was revoked.");
    }

    public function test_a_person_who_lacks_the_permission_by_any_role_is_given_the_standard_words(): void
    {
        [, $headers] = $this->signedIn();
        $other = $this->people->person();
        $this->grantRoleTo($other, $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$this->carrying([])]));

        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $headers)->assertStatus(403)
            ->assertJsonPath('error.message', 'You do not have permission to do that.');
    }

    public function test_a_role_that_carries_the_global_admin_permission_keeps_working_and_the_system_admins_left_are_unchanged(): void
    {
        $holder = $this->people->person();
        $role = $this->roleNeeding([Permission::SystemGlobalAdmin], [$this->carrying([])]);
        $holdings = $this->app->make(RoleGrantReader::class);
        $before = $holdings->lastingSystemAdmins();

        $this->grantRoleTo($holder, $role);

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($this->callerNow($holder), Permission::SystemGlobalAdmin), 'It keeps working past a certification it never had.');
        // The system admins are a set: the order they are read in is nobody's promise.
        $this->assertEqualsCanonicalizing([...$before, $holder->id], $holdings->lastingSystemAdmins(), 'Its holder keeps the system run.');
        $this->assertSame([], $this->app->make(RoleNeeds::class)->wouldStop($role, [$this->carrying([])]), 'Nobody would stop.');
    }

    public function test_the_daily_job_tells_the_board_and_the_other_system_admins_once_a_day_and_never_the_holder(): void
    {
        $start = now()->toImmutable();
        $holder = $this->people->person();
        $boardMember = $this->people->person();
        $otherAdmin = $this->people->person();
        $needed = $this->expiring();
        $role = $this->roleNeeding([Permission::SystemGlobalAdmin], [$needed]);
        $this->grantRoleTo($holder, $role);
        $this->grantRoleTo($boardMember, $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::BOARD))->sole());
        $this->app->make(SystemAdmins::class)->grant($otherAdmin);
        $this->grantTo($holder, $needed);

        $this->assertSame([], $this->stoppedAnnounced($holder), 'Nothing while it counts.');
        $this->runJob();
        $this->assertSame([], $this->stoppedAnnounced($holder));
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->runJob();
        $this->runJob();
        $announced = $this->stoppedAnnounced($holder);
        $this->assertSame([['personId' => $holder->public_id, 'roleId' => $role->public_id, 'certificationId' => $needed->public_id]], $announced, 'Once that day, though it ran twice.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 2));
        $this->runJob();
        $this->assertCount(2, $this->stoppedAnnounced($holder), 'Again the next day.');

        $told = $this->toldOf($holder, $role, $needed);
        $this->assertSame(['has expired'], array_values(array_unique(array_column($this->toldOf($holder, $role, $needed, true), 'standing'))), 'The words say it has expired.');
        $this->assertContains($boardMember->id, $told, 'The board is told.');
        $this->assertContains($otherAdmin->id, $told, 'Every other system admin is told.');
        $this->assertNotContains($holder->id, $told, 'The holder is never told by it.');
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($this->callerNow($holder), Permission::SystemGlobalAdmin), 'It keeps working all the while.');
    }

    public function test_a_revocation_tells_at_once_and_a_role_without_the_global_admin_permission_is_never_announced(): void
    {
        $holder = $this->people->person();
        $needed = $this->carrying([]);
        $role = $this->roleNeeding([Permission::SystemGlobalAdmin], [$needed]);
        $plainRole = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $this->grantRoleTo($holder, $role);
        $this->grantRoleTo($holder, $plainRole);
        $this->app->make(SystemAdmins::class)->grant($this->people->person());
        $holding = $this->grantTo($holder, $needed);

        $this->revoke($holding);

        $this->assertSame([['personId' => $holder->public_id, 'roleId' => $role->public_id, 'certificationId' => $needed->public_id]], $this->stoppedAnnounced($holder), 'At once, and only for the role that keeps working.');
        $this->assertSame(['was revoked'], array_values(array_unique(array_column($this->toldOf($holder, $role, $needed, true), 'standing'))), 'The words say it was revoked.');
        $this->runJob();
        $this->assertCount(1, $this->stoppedAnnounced($holder), 'The job does not tell it again that day.');
    }

    public function test_the_warnings_name_each_role_of_the_holder_that_needs_it_and_say_nothing_for_none(): void
    {
        $start = now()->toImmutable();
        $holder = $this->people->person();
        $needed = $this->expiring();
        $other = $this->expiring();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$needed]);
        $this->grantRoleTo($holder, $role);
        $this->grantRoleTo($holder, $this->roleNeeding([Permission::SystemGlobalAdmin], [$needed]));
        $holding = $this->grantTo($holder, $needed);
        $plain = $this->grantTo($holder, $other);
        $expiring = $this->entry(CertificationNotices::EXPIRING);
        $expired = $this->entry(CertificationNotices::EXPIRED);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $this->assertSame("Your role {$role->name} stops working when it expires.", $this->targetOf($expiring, HookName::CertificationExpiring, $holder, $holding)['roles'], 'A role that carries the global admin permission keeps working, so it is not named.');
        $this->assertSame('', $this->targetOf($expiring, HookName::CertificationExpiring, $holder, $plain)['roles'], 'None for a certification no role of theirs needs.');
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertSame("Your role {$role->name} has stopped working.", $this->targetOf($expired, HookName::CertificationExpired, $holder, $holding)['roles']);
    }

    /**
     * Run the daily job once.
     */
    private function runJob(): void
    {
        $this->app->call([new AnnounceStoppedSystemAdmins, 'handle']);
    }

    /**
     * What each `role.neededCertificationStopped` about a person carried, in the order announced.
     *
     * @param  Person  $holder  The person.
     * @return list<array<string, mixed>>
     */
    private function stoppedAnnounced(Person $holder): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === HookName::RoleNeededCertificationStopped && ($facts['personId'] ?? null) === $holder->public_id) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * The row keys of the people the notice tells of a hook about a holder, or what each is told.
     *
     * @param  Person  $holder  The holder.
     * @param  Role  $role  The role.
     * @param  Certification  $certification  The certification.
     * @param  bool  $words  Whether to answer what each is told in place of who.
     * @return list<mixed>
     */
    private function toldOf(Person $holder, Role $role, Certification $certification, bool $words = false): array
    {
        $entry = $this->entry(RoleNotices::NEEDED_CERTIFICATION_STOPPED);
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), HookName::RoleNeededCertificationStopped, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $holder->public_id, 'roleId' => $role->public_id, 'certificationId' => $certification->public_id], [], [], null, null, null);
        $told = [];
        foreach ($this->app->make(NeededCertificationStoppedReceivers::class)->getTargets($entry, $hook) as $target) {
            $this->assertSame("{$holder->display_name}", $target->parameters['person']);
            $told[] = $words ? $target->parameters : $target->recipient->person?->id;
        }

        return $told;
    }

    /**
     * A notice of the catalogue, by its key.
     *
     * @param  string  $key  Its key.
     */
    private function entry(string $key): NotificationEntry
    {
        return $this->app->make(NotificationCatalogue::class)->find($key) ?? throw new \LogicException("The notice {$key} is declared.");
    }

    /**
     * What the holder of a holding is told, as one of the two warnings fills it.
     *
     * @param  NotificationEntry  $entry  The warning.
     * @param  HookName  $name  Its hook.
     * @param  Person  $holder  The holder.
     * @param  CertificationHolding  $holding  The holding.
     * @return array<string, string>
     */
    private function targetOf(NotificationEntry $entry, HookName $name, Person $holder, CertificationHolding $holding): array
    {
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderByDesc('id')->firstOrFail();
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), $name, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $holder->public_id, 'certificationHoldingId' => $holding->public_id, 'certificationGrantId' => $grant->public_id], [], [], null, null, null);
        $targets = $this->app->make(HolderOfCertificationMoment::class)->getTargets($entry, $hook);
        $this->assertCount(1, $targets);

        return $targets[0]->parameters;
    }
}
