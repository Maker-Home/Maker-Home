<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Services\Access\PlaceRequirements;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\ApiTestCase;

/**
 * Whether each person on the roster of a class holds every certification required to enter (docs/design.md
 * MEM-22, MEM-5, CERT-2, SEC-10): worked out from the holdings that count now, by the reader the onboarding
 * tool's list of people keeps to, and given only to a caller who may see everyone's holdings, a personal
 * token included. A reader of the roster without that permission, an instructor who has
 * only the class, and a caller whose holding of it is limited to an area or a course are given none of it.
 * It is read in one statement for the page, however many people it lists. Each test reads in a transaction
 * it rolls back, with every mark of a certification as required to enter taken off the areas but its own,
 * so what other tests of the run marked is not required there.
 */
final class RosterHoldsToEnterTest extends AttendanceTestCase
{
    private const array ROSTER = [Permission::EventsRosterView, Permission::EventsRegistrationViewAll, Permission::MembersPersonView];

    public function test_a_reader_of_everyones_holdings_reads_who_holds_what_entering_requires_as_it_counts_now(): void
    {
        [$event, $required, $people] = $this->ground();
        [, $as] = $this->signedIn([...self::ROSTER, Permission::CertificationsHoldingView]);

        $this->alone($required, function () use ($event, $required, $people, $as): void {
            $this->assertSame(['holder' => true, 'lacking' => false, 'expired' => false, 'revoked' => false], ApiTestCase::withoutTags($this->read($event, $people, $as)));
            $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($people['lacking'], $required, $this->app->make(MembershipDays::class)->today()));
            $this->assertTrue($this->read($event, $people, $as)['lacking'], 'True once it is granted.');
        });
    }

    public function test_a_caller_who_may_not_see_everyones_holdings_is_given_none_of_it(): void
    {
        [$event, $required, $people] = $this->ground();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        [, $reader] = $this->signedIn(self::ROSTER);
        $callers = [
            'a reader of the roster without the permission' => $reader,
            'an instructor by the class alone' => $this->live($teacher),
            'a holder limited to the class\'s area' => $this->limited(HoldingLimitType::Area, $this->stored(Area::class)->whereKey($event->area_id)->sole()->public_id),
            'a holder limited to the class\'s course' => $this->limited(HoldingLimitType::Course, $this->courseOf($event)->public_id),
        ];

        $this->alone($required, function () use ($event, $people, $callers): void {
            $nothing = ['holder' => null, 'lacking' => null, 'expired' => null, 'revoked' => null];
            $this->assertSame(array_fill_keys(array_keys($callers), $nothing), array_map(fn (array $as): array => $this->read($event, $people, $as), $callers), 'Each reads nothing of it.');
        });
    }

    public function test_a_personal_token_reads_what_its_person_reads(): void
    {
        [$event, $required, $people] = $this->ground();
        [, $holdingsToken] = $this->signedInWithPersonalToken([...self::ROSTER, Permission::CertificationsHoldingView], $this->withFactor());
        [, $rosterToken] = $this->signedInWithPersonalToken(self::ROSTER, $this->withFactor());

        $this->alone($required, function () use ($event, $people, $holdingsToken, $rosterToken): void {
            $this->assertSame(['holder' => true, 'lacking' => false, 'expired' => false, 'revoked' => false], ApiTestCase::withoutTags($this->read($event, $people, $holdingsToken)), 'The token of a person who holds it.');
            $this->assertSame(['holder' => null, 'lacking' => null, 'expired' => null, 'revoked' => null], ApiTestCase::withoutTags($this->read($event, $people, $rosterToken)), 'The token of a person who does not.');
        });
    }

    public function test_the_attendance_writes_answer_the_registrant_by_the_same_rule(): void
    {
        [$event, , $people] = $this->ground();
        $meeting = $this->meetings($event)[0];
        $registrationOf = fn (Person $person): Registration => $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
        $this->travelTo($meeting->starts_at);
        [, $taker] = $this->signedIn([Permission::EventsAttendanceTake, ...self::ROSTER]);
        [, $shown] = $this->signedIn([Permission::EventsAttendanceTake, ...self::ROSTER, Permission::CertificationsHoldingView]);
        $absent = '/api/v1/eventRegistrations/'.$registrationOf($people['lacking'])->public_id.'/noShows/'.$meeting->public_id;
        $came = $registrationOf($people['holder']);
        $this->checkIn($event, $came, $meeting, $taker)->assertStatus(201);
        $completion = '/api/v1/eventRegistrations/'.$came->public_id.'/completion';

        $answers = [
            'a no-show marked' => $this->callOperation('PUT', $absent, headers: $taker)->assertStatus(200)->json(),
            'a no-show cleared' => $this->callOperation('DELETE', $absent, headers: $taker)->assertStatus(200)->json(),
            'a completion marked' => $this->callOperation('PUT', $completion, [], $taker)->assertStatus(200)->json(),
            'a completion cleared' => $this->callOperation('DELETE', $completion, headers: $taker)->assertStatus(200)->json(),
        ];

        $this->assertSame(array_fill_keys(array_keys($answers), null), array_map(fn (mixed $answer): ?bool => $this->shown((array) $answer), $answers), 'No key from any of them.');
        $this->assertIsBool($this->shown((array) $this->callOperation('PUT', $absent, headers: $shown)->assertStatus(200)->json()), 'Given to a caller who may see everyone\'s holdings.');
    }

    public function test_it_is_read_in_the_same_statements_for_one_registrant_and_for_four(): void
    {
        [$event, $required, $people] = $this->ground();
        $alone = $this->aClass();
        $one = [$this->registered($alone, $people['holder'])];
        $four = array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        $answers = $this->app->make(RegistrationAnswers::class);
        $answers->registrants($event, $four);

        $this->alone($required, function () use ($answers, $event, $alone, $one, $four): void {
            $this->assertSame(
                $this->statementsOf(static fn (): mixed => $answers->registrants($alone, $one)),
                $this->statementsOf(static fn (): mixed => $answers->registrants($event, $four)),
            );
            $this->assertCount(1, array_filter($answers->registrants($event, $four), static fn (mixed $row): bool => $row->certifications?->holdsCertificationsToEnter === true));
        });
    }

    /**
     * A class with four people on its roster, and a certification an area with none above it marks as
     * required to enter, lasting thirty days: one holds it, one never did, one holds it from a period run
     * out, and one had it revoked.
     *
     * @return array{0: Event, 1: Certification, 2: array<string, Person>}
     */
    private function ground(): array
    {
        $event = $this->aClass();
        $required = $this->certificationOf($this->courseOf($this->aClass()), validityDays: 30);
        $holdings = $this->app->make(CertificationHoldings::class);
        $days = $this->app->make(MembershipDays::class);
        $people = [];
        foreach (['holder' => 0, 'lacking' => null, 'expired' => -40, 'revoked' => 0] as $case => $offset) {
            $person = $this->member(null);
            if ($offset !== null) {
                $this->assertTrue($holdings->grantFromImport($person, $required, $days->dayOf(now()->addDays($offset))));
            }
            $this->registered($event, $person);
            $people[$case] = $person;
        }
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $people['revoked']->id)->where('certification_id', $required->id)->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $holdings->revoke($holding, ActedBy::system(), 'Sample reason.');
        $area = $this->ground->area();
        $marked = $this->app->make(PlaceRequirements::class)->setForArea($this->stored(Area::class)->whereKey($area->key)->sole(), [['certificationId' => $required->public_id, 'required' => true]]);
        $this->assertInstanceOf(Area::class, $marked);

        return [$event, $required, $people];
    }

    /**
     * Read in a transaction rolled back after it, with every mark of a certification as required to enter
     * taken off but the one of the certification given.
     *
     * @param  Certification  $required  The test's own certification required to enter.
     * @param  \Closure(): void  $work  The reads.
     */
    private function alone(Certification $required, \Closure $work): void
    {
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($required): void {
                DB::table('area_certifications')->where('required', true)->where('certification_id', '<>', $required->id)->update(['required' => false]);
            });
            $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * What the roster gives the caller of each person, by the name the test gives them: true or false, or
     * null where the row carries no `certifications` at all.
     *
     * @param  Event  $event  The class.
     * @param  array<string, Person>  $people  The people, by name.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, ?bool>
     */
    private function read(Event $event, array $people, array $as): array
    {
        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && is_array($item['person'] ?? null)) {
                $rows[$item['person']['id']] = $item;
            }
        }
        $read = [];
        foreach ($people as $case => $person) {
            $this->assertArrayHasKey($person->public_id, $rows, "{$case} is on the roster.");
            $read[$case] = $this->shown($rows[$person->public_id]);
        }

        return $read;
    }

    /**
     * What one registrant's answer gives: the value where it carries `certifications`, which then holds a
     * true or false and nothing else, and null only where it carries no `certifications` key at all.
     *
     * @param  array<array-key, mixed>  $row  The registrant as answered.
     */
    private function shown(array $row): ?bool
    {
        if (! array_key_exists('certifications', $row)) {
            return null;
        }
        $this->assertIsArray($row['certifications']);
        $this->assertSame(['holdsCertificationsToEnter'], array_keys($row['certifications']), 'Given, it is never empty.');
        $this->assertIsBool($row['certifications']['holdsCertificationsToEnter']);

        return $row['certifications']['holdsCertificationsToEnter'];
    }

    /**
     * A person who reads the roster whole, and holds the permission to see holdings only through a role
     * limited to one record.
     *
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record's id.
     * @return array<string, string> The header that names them.
     */
    private function limited(HoldingLimitType $type, string $recordId): array
    {
        [$person, $as] = $this->signedIn(self::ROSTER);
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $area === PermissionArea::Certifications ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));

        return $as;
    }

    /**
     * A person signed in with a second factor just proven, so the relationship `instructor` holds.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A person with a sign-in and an authenticator app set up, so a personal token of theirs holds their
     * role's powers.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        return $count;
    }
}
