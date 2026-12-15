<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Services\NoShows\BlockedRegistrationNotices;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Notifications\NotificationTarget;
use App\Support\People\NewPerson;
use App\Support\RateLimits\RateLimitTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\NoShows\CountingTargets;

/**
 * The address a caller nobody signed in types, where it is on file for a person blocked from registering
 * (docs/design.md EVT-4, EVT-21, SEC-14): buying seats, with a walk-in code as without, and joining
 * a waitlist are refused in the same words and nothing more, nothing is written, the address is counted
 * still, and the worker emails the blocked person at that address once a day; taking an offer by the
 * place's link meets the same check. An address on file and not
 * blocked, and one on file for nobody, register as ever, and no email goes where nothing was refused. The
 * check runs as many statements whatever the address is on file for.
 */
final class BlockedAddressTest extends BlockedRegisteringTestCase
{
    public function test_an_address_of_a_blocked_person_is_refused_in_the_same_words_writing_nothing_and_counted_still(): void
    {
        $member = $this->member();
        $block = $this->block($member);
        $address = $this->addressOf($member);
        $counted = $this->countingTargets();
        $session = $this->openClass(seats: 5);
        $full = $this->fullClass()[0];

        $bought = $this->buy($session, $this->nonmember(['email' => strtoupper($address)]));
        $joined = $this->join($full, ['email' => $address, 'quantity' => 1]);

        $this->assertRefused($bought);
        $this->assertRefused($joined);
        $this->assertSame(0, $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->count(), 'Nothing is held.');
        $this->assertSame(0, $this->stored(SessionWaitlistEntry::class)->where('session_id', $full->id)->where('address', $address)->count());
        $fingerprint = RateLimitTarget::typedAddress($address, $this->app->make(AddressFingerprints::class))->subject;
        $this->assertSame([$fingerprint, $fingerprint], $counted->subjects, 'Each call counts the address typed.');

        $this->assertSame(2, $this->workBlockedNotices());

        $sent = $this->sentTo($member);
        $this->assertCount(2, $sent, 'Each call hands it over, under one cause.');
        $this->assertSame($address, $sent[0]['target']->recipient->email);
        $this->assertSame(['day' => $this->dayOf($block)], ApiTestCase::withoutTags($sent[0]['target']->parameters));
        $this->assertCount(1, array_unique(array_column($sent, 'origin')), 'One cause on one day, so the notifier sends it once.');
        $this->travelTo(now()->addDay());
        $this->buy($session, $this->nonmember(['email' => $address]));
        $this->workBlockedNotices();
        $this->assertCount(2, array_unique(array_column($this->sentTo($member), 'origin')), 'A new day is a new cause.');
    }

    public function test_an_event_walk_in_code_used_without_signing_in_meets_the_same_check(): void
    {
        $member = $this->member();
        $this->block($member);
        $session = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $this->registrations->registered($session, $this->member());
        $code = $this->code($session);

        $this->assertRefused($this->buyWith($session, $code, more: ['email' => $this->addressOf($member)]));

        $this->buyWith($session, $code)->assertStatus(201);
    }

    public function test_an_address_on_file_and_not_blocked_and_one_on_file_for_nobody_register_and_are_sent_nothing_of_a_block(): void
    {
        $member = $this->member();
        $this->block($member, 'pending');
        $session = $this->openClass(seats: 5);

        $this->buy($session, $this->nonmember(['email' => $this->addressOf($member)]))->assertStatus(201);
        $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->join($this->fullClass()[0], $this->visitor())->assertStatus(201);

        $this->assertSame(0, $this->workBlockedNotices(), 'Nothing was refused, so no email is pushed.');
        $this->assertSame([], $this->sentTo($member));
    }

    public function test_taking_an_offer_without_signing_in_where_the_places_address_is_a_blocked_persons_is_refused_as_the_form_is(): void
    {
        [$session, [$registration]] = $this->fullClass();
        $member = $this->member();
        $address = $this->addressOf($member);
        $id = (string) $this->join($session, ['email' => $address, 'quantity' => 1])->assertStatus(201)->json('id');
        $this->block($member);
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, $address)[0]->values()), WaitlistLinks::PATH));

        $taken = $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['name' => 'Sample Waiting'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);

        $this->assertRefused($taken);
        $this->assertNull($this->entry($id)->ended_at, 'The place stays as it was.');
        $this->assertSame(0, $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->count(), 'Nothing is held.');
    }

    public function test_the_check_of_an_address_runs_the_same_statements_whatever_is_on_file(): void
    {
        $blocked = $this->member();
        $this->block($blocked);
        $brought = 'brought-'.bin2hex(random_bytes(5)).'@example.org';
        $this->brought($brought);
        $session = $this->openClass(seats: 5);
        $checks = $this->app->make(RegistrationChecks::class);
        $addresses = ['nobody' => 'nobody-'.bin2hex(random_bytes(5)).'@example.org', 'notBlocked' => $this->addressOf($this->member()), 'blocked' => $this->addressOf($blocked), 'brought' => $brought];
        $checks->joinRefusal($session, null, 1, $addresses['nobody']);

        $counts = [];
        foreach ($addresses as $on => $address) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $refusal = $checks->joinRefusal($session, null, 1, $address);
            DB::disableQueryLog();
            $this->assertSame($on === 'blocked', $refusal?->code === RefusalCode::EmailRefused, $on);
            $statements = array_map(static fn (array $query): string => (string) $query['query'], DB::getQueryLog());
            $last = array_key_first(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'registration_blocks')));
            $this->assertNotNull($last, $on.': the blocks are asked of whomever it is on file for.');
            $counts[$on] = $last + 1;
        }

        $this->assertCount(1, array_unique($counts), 'The check runs as many statements for each: '.json_encode($counts));
    }

    /**
     * Hold an answer to the refusal of an address    /**
     * Hold an answer to the refusal of an address: 422 with these words and nothing more.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(['code' => 'emailRefused', 'message' => self::ADDRESS_WORDS, 'devMessage' => self::ADDRESS_WORDS, 'fields' => ['email' => self::ADDRESS_WORDS]], ApiTestCase::withoutTags($response->json('error')));
    }

    /**
     * The address a person signs in with.
     *
     * @param  Person  $person  The person.
     */
    private function addressOf(Person $person): string
    {
        $address = $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value;
        $this->assertIsString($address);

        return $address;
    }

    /**
     * A person the move brought from the old system, who signs in with no address and holds this one
     * confirmed, linked from an import source of the test's own.
     *
     * @param  string  $address  The address.
     */
    private function brought(string $address): Person
    {
        $records = $this->app->make(PersonRepository::class);

        return DB::transaction(static function () use ($records, $address): Person {
            $person = $records->create(new NewPerson('Sample Brought', email: $address, emailConfirmed: true));
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();

            return $person;
        });
    }

    /**
     * The emails of a refused address handed to the notifier for a person.
     *
     * @param  Person  $person  The person.
     * @return list<array{key: string, target: NotificationTarget, origin: string}>
     */
    private function sentTo(Person $person): array
    {
        return array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === BlockedRegistrationNotices::REFUSED && $sent['target']->recipient->person?->id === $person->id));
    }

    /**
     * A limit by target that counts nothing over and keeps each target it is asked of, in place of the
     * limiter.
     */
    private function countingTargets(): CountingTargets
    {
        $counting = new CountingTargets;
        $this->swap(TargetLimit::class, $counting);

        return $counting;
    }
}
