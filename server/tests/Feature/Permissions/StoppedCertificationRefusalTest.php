<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * A refusal for a missing permission names the certification that would give it, were its holding
 * counting (docs/design.md CERT-6, CERT-9, PRM-8, API-3): its words say that it has run out, or that it
 * was revoked, the one that stopped last where several would; the code and the permission named stay; a
 * person who never held one is given the standard words; it
 * is read only on that refusal, in the same statements however many holdings stopped, and never on a yes.
 * The clock is stopped at the start of each test.
 */
final class StoppedCertificationRefusalTest extends CertificationSourcesTestCase
{
    /** The words of a refusal for a missing permission that names nothing. */
    private const string STANDARD = 'You do not have permission to do that.';

    public function test_an_expired_and_a_lapsed_holding_are_named_as_run_out_and_a_revoked_one_as_revoked(): void
    {
        $start = now()->toImmutable();
        $expired = $this->people->person();
        $revoked = $this->people->person();
        $expiring = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS);
        $forever = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($expired, $expiring);
        $this->revoke($this->grantTo($revoked, $forever));

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        // Each signs in afresh, since a sign-in does not last the days the holding took to run out.
        [, $expiredHeaders] = $this->signedIn(person: $expired);
        [, $revokedHeaders] = $this->signedIn(person: $revoked);
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $expiredHeaders)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.permission', Permission::MembersPersonListView->value)
            ->assertJsonPath('error.message', "You can't do this while {$expiring->name} has expired. Renew it to carry on.");
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $revokedHeaders)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.permission', Permission::MembersPersonListView->value)
            ->assertJsonPath('error.message', "You can't do this since {$forever->name} was revoked.");

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 1));
        $this->assertWords("You can't do this while {$expiring->name} has expired. Renew it to carry on.", $expired, 'A lapsed holding has run out as well.');
    }

    public function test_of_several_the_holding_that_stopped_last_is_named(): void
    {
        $start = now()->toImmutable();
        $expiredFirst = $this->people->person();
        $revokedFirst = $this->people->person();
        $expiring = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS);
        $forever = $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($expiredFirst, $expiring);
        $later = $this->grantTo($expiredFirst, $forever);
        $this->grantTo($revokedFirst, $expiring);
        $this->revoke($this->grantTo($revokedFirst, $forever));

        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 5));
        $this->revoke($later);

        $this->assertWords("You can't do this since {$forever->name} was revoked.", $expiredFirst);
        $this->assertWords("You can't do this while {$expiring->name} has expired. Renew it to carry on.", $revokedFirst);
    }

    public function test_a_person_who_never_held_one_and_one_whose_certification_gives_another_permission_are_given_the_standard_words(): void
    {
        $start = now()->toImmutable();
        $never = $this->people->person();
        $other = $this->people->person();
        $this->grantTo($other, $this->carrying([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit], validityDays: self::VALIDITY_DAYS));
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));

        $this->assertWords(self::STANDARD, $never);
        $this->assertWords(self::STANDARD, $other, 'A certification that gives another permission is not named.');
    }

    public function test_the_refusal_reads_the_same_statements_however_many_stopped_and_a_yes_reads_none_of_them(): void
    {
        $start = now()->toImmutable();
        $one = $this->people->person();
        $three = $this->people->person();
        [$byRole] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        [$byRoleAndStopped] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $this->grantTo($one, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS));
        foreach ([0, 1, 2] as $each) {
            $this->grantTo($three, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS));
        }
        $this->grantTo($byRoleAndStopped, $this->carrying([Permission::MembersPersonIdentify, Permission::MembersPersonListView], validityDays: self::VALIDITY_DAYS));
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $counts = $this->statementsOf([$one, $three, $byRole, $byRoleAndStopped]);

        $this->assertSame($counts[0], $counts[1], 'One holding that stopped costs a refusal what three do.');
        $this->assertSame($counts[2], $counts[3], 'A yes reads nothing of a holding that stopped.');
    }

    /**
     * That a person refused the permission to list people is told these words.
     *
     * @param  string  $words  The words.
     * @param  Person  $person  The person, refused.
     * @param  string  $message  What it shows.
     */
    private function assertWords(string $words, Person $person, string $message = ''): void
    {
        $refused = $this->getAuthorizer()->checkOperation($this->callerNow($person), Permission::MembersPersonListView);
        $this->assertInstanceOf(Refusal::class, $refused, $message);
        $this->assertSame('permissionMissing', $refused->code->value, $message);
        $this->assertSame(Permission::MembersPersonListView, $refused->permission, $message);
        $this->assertSame($words, $refused->message, $message);
    }

    /**
     * How many statements the permission function runs to answer each person whether they may list people,
     * with nothing kept of any caller.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private function statementsOf(array $people): array
    {
        $callers = array_map(fn (Person $person): Caller => $this->callerNow($person), $people);
        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $counts = [];
        foreach ($callers as $caller) {
            $answers = $this->getAuthorizer();
            $statements = 0;
            $answers->checkOperation($caller, Permission::MembersPersonListView);
            $counts[] = $statements;
        }

        return $counts;
    }
}
