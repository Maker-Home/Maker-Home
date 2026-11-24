<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\Standing;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\GraceExtensionService;
use App\Services\Memberships\GraceExtensionsTable;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\StandingService;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Memberships\GraceExtensionSettings;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;

/**
 * An admin extends the grace of one membership, with a reason, and clears it (docs/design.md PAY-26, MEM-6,
 * API-22): the membership stands in grace through the later of the plan's grace and the extension's day and
 * lapses the day after; one made while lapsed brings it back into grace and leaves the days before it as
 * they were; one earlier than the plan's grace changes nothing; a later one replaces an earlier; a clearing
 * puts the plan's grace back. Extending collects nothing. The lapse is announced once. The extension and
 * its reason are given to whoever sees the member's admin facts, never to the member and never in the log.
 * A key given the permission extends one and is recorded; a person and a key are refused a membership
 * that covers the person answerable. Standing decides who is let in and billed, so the clock is stopped
 * and each protection has its test.
 */
final class GraceExtensionTest extends MembershipsTestCase
{
    /** What an admin who works recovery cases holds. */
    private const array ADMIN = [Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** The reason given. */
    private const string REASON = 'Between jobs; will pay at the end of the month.';

    public function test_an_extension_holds_a_membership_in_grace_to_its_day_and_it_lapses_the_day_after_with_nothing_owed(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        $owedBefore = $this->moneyRows($membership);
        $planEnd = 14 - 3;

        $answer = $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $answer->assertJsonPath('standing', 'grace')->assertJsonPath('graceExtension.until', $this->fixture->day(20))->assertJsonPath('graceExtension.reason', self::REASON);
        $this->assertSame(Standing::Grace, $this->standingOn($membership, $planEnd + 1), 'Past the plan\'s grace, still in grace.');
        $this->assertSame(Standing::Grace, $this->standingOn($membership, 20));
        $this->assertSame(Standing::Lapsed, $this->standingOn($membership, 21));
        $this->travel(20)->days();
        $this->assertSame(Standing::Grace, $this->standingNow($membership));
        $this->travel(1)->days();
        $this->assertSame(Standing::Lapsed, $this->standingNow($membership));
        $this->assertSame($owedBefore, $this->moneyRows($membership), 'Extending raises nothing and charges nothing.');
    }

    public function test_a_row_applies_from_the_moment_it_is_made_and_a_look_back_earlier_that_day_reads_without_it(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(15));
        $this->freezeTime();
        $membership = $this->paid(-10, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200);
        $this->travel(15)->days();
        [, $as] = $this->signedIn(self::ADMIN);
        $standings = $this->app->make(MembershipStandings::class);
        $extensions = $this->app->make(GraceExtensionService::class);
        $morning = now()->toImmutable()->subHours(6);

        $this->clear($membership, $as)->assertStatus(200)->assertJsonPath('standing', 'lapsed');

        $this->assertSame(Standing::Grace, $standings->membershipAt($membership, $morning), 'Earlier the same day, the clearing was not yet made.');
        $this->assertSame(Standing::Lapsed, $standings->membershipAt($membership, now()->toImmutable()));
        $this->assertSame([$membership->id => $this->fixture->day(5)], $extensions->graceEndsOn([$membership], $morning), 'The seam reads it by the moment too.');
        $this->assertSame([], $extensions->graceEndsOn([$membership], now()->toImmutable()));
        $this->travelBack();
    }

    public function test_an_extension_belongs_to_the_term_unpaid_when_it_was_made_and_a_later_terms_grace_is_the_plans(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->extend($membership, $this->fixture->day(60), $as)->assertStatus(200);
        $this->assertSame(Standing::Grace, $this->standingOn($membership, 30));

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->recordPeriod($membership, $this->fixture->day(-2), $this->fixture->day(10), MembershipWriter::Payment));

        $this->assertSame(Standing::Grace, $this->standingOn($membership, 10 + 14), 'The next term\'s grace is the plan\'s.');
        $this->assertSame(Standing::Lapsed, $this->standingOn($membership, 10 + 15), 'The extension gives nothing once its term is paid.');
        $this->read($membership, $as)->assertJsonPath('standing', 'good')->assertJsonPath('graceExtension', null);
    }

    public function test_grace_is_extended_only_while_in_grace_and_to_no_more_than_the_settings_days(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);
        $lapsed = $this->paid(-40, -20);
        $good = $this->paid(-5, 20);
        $inGrace = $this->paid(-33, -3);

        $refused = $this->extend($lapsed, $this->fixture->day(5), $as)->assertStatus(409)->assertJsonPath('error.code', 'notInGrace');
        $this->extend($good, $this->fixture->day(25), $as)->assertStatus(409)->assertJsonPath('error.code', 'notInGrace');
        $pending = $this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $pending);
        $this->extend($pending, $this->fixture->day(5), $as)->assertStatus(409)->assertJsonPath('error.code', 'notInGrace');
        $this->extend($inGrace, $this->fixture->day(91), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.until', 'Choose a day no more than 90 days from today, on or before '.$this->fixture->day(90).'.');
        $this->settings->set(GraceExtensionSettings::MOST_DAYS, 10);
        $this->extend($inGrace, $this->fixture->day(11), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->extend($inGrace, $this->fixture->day(10), $as)->assertStatus(200);

        $this->assertSame('You can extend grace only while a membership is in grace.', $refused->json('error.message'));
        $this->assertSame(0, $this->stored(GraceExtension::class)->whereIn('membership_id', [$lapsed->id, $good->id, $pending->id])->count());
        $this->assertSame(Standing::Lapsed, $this->standingNow($lapsed));
    }

    public function test_one_earlier_than_the_plans_grace_changes_nothing_and_a_later_one_replaces_it(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        $planEnd = 14 - 3;

        $this->extend($membership, $this->fixture->day(2), $as)->assertStatus(200);
        $this->assertSame([Standing::Grace, Standing::Lapsed], [$this->standingOn($membership, $planEnd), $this->standingOn($membership, $planEnd + 1)], 'The plan\'s grace stands where it runs later.');
        $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200)->assertJsonPath('graceExtension.until', $this->fixture->day(20));
        $this->assertSame([Standing::Grace, Standing::Lapsed], [$this->standingOn($membership, 20), $this->standingOn($membership, 21)]);
        $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200);

        $this->assertSame(2, $this->stored(GraceExtension::class)->where('membership_id', $membership->id)->count(), 'The same day and reason again adds nothing.');
    }

    public function test_a_clearing_puts_the_plans_grace_back_and_clearing_again_is_refused(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-10, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200);
        $this->travel(15)->days();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->clear($membership, $as)->assertStatus(200)->assertJsonPath('standing', 'lapsed')->assertJsonPath('graceExtension', null);
        $again = $this->clear($membership, $as)->assertStatus(409)->assertJsonPath('error.code', 'noGraceExtension');

        $again->assertJsonPath('error.message', "This membership's grace was not extended.");
        $rows = array_values($this->stored(GraceExtension::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all());
        $this->assertSame([[$this->fixture->day(5), self::REASON], [null, null]], array_map(static fn (GraceExtension $row): array => [$row->until, $row->reason], $rows), 'A clearing is a row of its own; the extension stays as it was written.');
        $this->clear($this->paid(-33, -3), $as)->assertStatus(409)->assertJsonPath('error.code', 'noGraceExtension');
    }

    public function test_an_extension_reaches_every_reading_of_standing_and_the_lapse_after_it_is_announced_once(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-1, 5);
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $announcements = $this->app->make(MembershipAnnouncements::class);
        $this->travel(5 + 3)->days();
        $announcements->announceChanges();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(200);

        $this->travel(15)->days();
        $standings = $this->app->make(MembershipStandings::class);
        $this->assertSame(Standing::Grace, $standings->personNow($holder)->standing, 'Past the plan\'s grace.');
        $this->assertSame(Standing::Grace, $standings->peopleStandingsNow([$holder])[$holder->id]->standing, 'A queue reads it person by person as well.');
        $this->assertSame(Standing::Grace, $standings->peopleNow([$holder])[$holder->id]);
        $announcements->announceChanges();
        $this->assertSame([], $this->announced(HookName::MembershipLapsed, $membership->public_id), 'No lapse on the plan\'s last day of grace.');
        $this->travel(6)->days();
        $announcements->announceChanges();
        $announcements->announceChanges();
        $this->assertSame(Standing::Lapsed, $standings->personNow($holder)->standing);
        $this->assertCount(1, $this->announced(HookName::MembershipLapsed, $membership->public_id), 'The lapse after it is announced once.');
        $this->assertCount(1, $this->announced(HookName::MembershipGraceStarted, $membership->public_id), 'Grace is announced once, when the paid days ran out.');
        $this->assertStringNotContainsString(self::REASON, json_encode($this->hooks->announced, JSON_THROW_ON_ERROR), 'No hook carries the reason.');
    }

    public function test_the_extension_is_given_to_who_sees_the_members_admin_facts_and_never_to_the_member_or_the_log(): void
    {
        $this->freezeTime();
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $holder = $this->people->person();
        $membership = $this->paid(-33, -3, $holder);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $this->extend($membership, $this->fixture->day(5), $as)->assertStatus(200);
        [, $own] = $this->signedIn(person: $holder);

        $this->read($membership, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('graceExtension.until', $this->fixture->day(5))->assertJsonPath('graceExtension.reason', self::REASON)
            ->assertJsonPath('graceExtension.extendedBy.id', $admin->public_id)->assertJsonPath('graceExtension.extendedAt', now()->utc()->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonMissingPath('graceExtension.extendedByIntegrationKeyId');
        $this->read($membership, $own)->assertStatus(200)->assertJsonPath('standing', 'grace')->assertJsonMissingPath('graceExtension');
        $this->assertStringNotContainsString(self::REASON, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The reason is never logged.');
        $this->assertStringContainsString($membership->public_id, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The search of the log finds what is put there on purpose.');
    }

    public function test_each_refusal_writes_nothing(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        [, $as] = $this->signedIn(self::ADMIN);
        [, $unable] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $ended = $this->paid(-33, -3);
        $this->app->make(Memberships::class)->end($ended, $this->fixture->day(-1), 'Moved away.', ActedBy::person($this->people->person()));

        $this->extend($membership, $this->fixture->day(5), $unable)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->extend($ended, $this->fixture->day(5), $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');
        $this->clear($ended, $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');
        $this->extend($membership, $this->fixture->day(-1), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.until', 'Choose a day from today on.');
        $this->callOperationFromRead('PUT', $this->path($membership), ['until' => $this->fixture->day(5)], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', $this->path($membership), ['until' => $this->fixture->day(5), 'reason' => ' '], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', $this->path($membership), ['until' => $this->fixture->day(5), 'reason' => self::REASON, 'other' => 1], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', '/api/v1/memberships/'.$this->unknownId()->value.'/graceExtension', ['until' => $this->fixture->day(5), 'reason' => self::REASON], $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(GraceExtension::class)->whereIn('membership_id', [$membership->id, $ended->id])->count());
    }

    public function test_nobody_extends_the_grace_of_a_membership_that_covers_them_and_a_key_is_refused_its_makers(): void
    {
        $this->freezeTime();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $own = $this->paid(-33, -3, $admin);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $makers = $this->paid(-33, -3, $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole());
        ['membership' => $family, 'adult' => $adult] = $this->fixture->family();
        [, $asAdult] = $this->signedIn(self::ADMIN, person: $adult);

        $refused = $this->extend($own, $this->fixture->day(5), $as)->assertJsonPath('error.code', 'ownRecord');
        $byKey = $this->extend($makers, $this->fixture->day(5), KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRecord');
        $this->extend($family, $this->fixture->day(5), $asAdult)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame($refused->getStatusCode(), $byKey->getStatusCode());
        $this->assertSame("You can't change the grace of your own membership. Another admin does.", $refused->json('error.message'));
        $this->assertSame($refused->json('error.message'), $byKey->json('error.message'));
        $this->assertSame(0, $this->stored(GraceExtension::class)->whereIn('membership_id', [$own->id, $makers->id, $family->id])->count());
    }

    public function test_a_key_extends_and_clears_and_each_row_names_the_key(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);
        $someone = $this->people->person();

        $first = $this->extend($membership, $this->fixture->day(5), $headers)->assertStatus(200)->assertJsonPath('graceExtension.until', $this->fixture->day(5));
        $this->extend($membership, $this->fixture->day(5), $headers)->assertStatus(200);
        $this->clear($membership, KeysAlone::headers($made))->assertStatus(200);

        $first->assertJsonPath('graceExtension.extendedBy', null);
        $rows = array_values($this->stored(GraceExtension::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all());
        $this->assertCount(2, $rows, 'The repeat adds nothing.');
        foreach ($rows as $row) {
            $this->assertSame([null, $made->key->id], [$row->extended_by_person_id, $row->extended_by_integration_key_id]);
            $this->assertActorIsTheKey($row->public_id, $made);
        }
        KeyColumnChecks::assertHeld($this, $this->app, 'grace_extensions', $rows[0]->id, 'extended', $someone->id);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys_and_a_key_without_the_permission_is_refused(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $seeing] = $this->signedIn([...self::ADMIN, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn(self::ADMIN);

        $this->extend($membership, $this->fixture->day(5), KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(GraceExtension::class)->where('membership_id', $membership->id)->count());
        $this->extend($membership, $this->fixture->day(5), KeysAlone::headers($made))->assertStatus(200);

        $this->read($membership, $seeing)->assertJsonPath('graceExtension.extendedByIntegrationKeyId', $made->key->public_id)->assertJsonPath('graceExtension.extendedBy', null);
        $this->read($membership, $unseeing)->assertJsonMissingPath('graceExtension.extendedByIntegrationKeyId')->assertJsonPath('graceExtension.until', $this->fixture->day(5));
    }

    public function test_a_personal_token_records_its_person(): void
    {
        $this->freezeTime();
        $first = $this->paid(-33, -3);
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, $person);

        $this->extend($first, $this->fixture->day(5), $token)->assertStatus(200);

        $row = $this->stored(GraceExtension::class)->where('membership_id', $first->id)->sole();
        $this->assertSame([$person->id, null], [$row->extended_by_person_id, $row->extended_by_integration_key_id]);
    }

    public function test_while_the_table_is_pending_standing_reads_the_plans_grace_and_a_person_and_a_key_are_answered_unavailable(): void
    {
        $this->freezeTime();
        $membership = $this->paid(-33, -3);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        [, $as] = $this->signedIn(self::ADMIN);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE grace_extensions');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $extensions = new GraceExtensionService(new GraceExtensionsTable($this->app->make(ConnectionResolverInterface::class)), $this->app->make(MembershipDays::class));

            $this->assertSame([], $extensions->historiesOf([$membership]), 'No membership has an extension, so standing reads the plan\'s grace as before.');
            $this->assertNull($extensions->historyBeside([$membership->id]), 'Nothing is read beside the spans.');
            $this->assertSame([], $extensions->byKeys([1]));
            $this->assertSame([], $extensions->graceEndsOn([$membership], now()->toDateTimeImmutable()));
            $this->assertNull($extensions->newestOf($membership));
            $this->extend($membership, $this->fixture->day(20), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't extend grace with an integration key until the update finishes.");
            $this->app->instance(GraceExtensionsTable::class, new GraceExtensionsTable($this->app->make(ConnectionResolverInterface::class)));
            $this->extend($membership, $this->fixture->day(20), $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't extend grace until the update finishes.");
            $this->app->instance(GraceExtensions::class, $extensions);
            $standing = $this->app->build(StandingService::class)->factsOf([$membership])[$membership->id]->standingOn($this->fixture->day(12), false);
            $this->assertSame(Standing::Lapsed, $standing, 'Standing reads the spans alone, as before.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue($this->app->make(GraceExtensionsTable::class)->isThere(), 'The table is there once its migration is applied.');
    }

    public function test_a_page_of_memberships_reads_their_extensions_in_the_same_statements_however_many_there_are(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn([...self::ADMIN, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $list = fn (): TestResponse => $this->callOperation('GET', '/api/v1/memberships?limit=50', headers: $as)->assertStatus(200);
        $first = $this->paid(-33, -3);
        $list();

        $alone = $this->statementsOf($list);
        $this->extend($first, $this->fixture->day(5), $as)->assertStatus(200);
        $aloneExtended = $this->statementsOf($list);
        $more = [$this->paid(-33, -3), $this->paid(-33, -3), $this->paid(-33, -3)];
        $many = $this->statementsOf($list);
        foreach ($more as $offset => $membership) {
            $this->extend($membership, $this->fixture->day($offset + 6), $as)->assertStatus(200);
        }
        $manyExtended = $this->statementsOf($list);

        $this->assertSame($many, $manyExtended, 'The extensions of four cost what the extension of one does.');
        $this->assertLessThanOrEqual(3, $aloneExtended - $alone, 'The rows, the admins who made them and their keys, each read once.');
    }

    /**
     * Extend a membership's grace through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $until  The last day.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function extend(Membership $membership, string $until, array $headers): TestResponse
    {
        return $this->callOperationFromRead('PUT', $this->path($membership), ['until' => $until, 'reason' => self::REASON], $headers);
    }

    /**
     * Clear a membership's extension through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function clear(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperationFromRead('DELETE', $this->path($membership), null, $headers);
    }

    /**
     * Read a membership through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function read(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, null, $headers);
    }

    /**
     * The path of a membership's grace extension.
     *
     * @param  Membership  $membership  The membership.
     */
    private function path(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/graceExtension';
    }

    /**
     * A membership's own standing on a day counted from today.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $offset  Days from today.
     */
    private function standingOn(Membership $membership, int $offset): Standing
    {
        return $this->app->make(MembershipStandings::class)->factsOf([$membership])[$membership->id]->standingOn($this->fixture->day($offset), false);
    }

    /**
     * A membership's own standing now, by the clock.
     *
     * @param  Membership  $membership  The membership.
     */
    private function standingNow(Membership $membership): Standing
    {
        return $this->app->make(MembershipStandings::class)->ownStandingsAt([$membership], $this->app->make(MembershipDays::class)->now())[$membership->id];
    }

    /**
     * How many invoices and charges the membership's holder has.
     *
     * @param  Membership  $membership  The membership.
     * @return array{0: int, 1: int}
     */
    private function moneyRows(Membership $membership): array
    {
        return [
            $this->stored(Invoice::class)->where('payer_person_id', $membership->payer_person_id)->count(),
            $this->stored(Charge::class)->where('person_id', $membership->payer_person_id)->count(),
        ];
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }

    /**
     * A membership on a new plan of the fixture's grace, with one paid span counted in days from today.
     *
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     * @param  ?Person  $holder  Who holds it; a new person when null.
     */
    private function paid(int $from, int $through, ?Person $holder = null): Membership
    {
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($holder ?? $this->people->person(), $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }
}
