<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * A refusal for a missing permission names the certification that would give it, were its holding counting, saying that
 * it has run out or was revoked (CERT-6, CERT-9, PRM-8, API-3).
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
}
