<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\People\SignInAddresses;
use App\Contracts\RateLimits\TargetLimit;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\NoShows\BlockedRegistrationNotices;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Notifications\NotificationTarget;
use App\Support\RateLimits\RateLimitTarget;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\NoShows\CountingTargets;

/**
 * The address a caller nobody signed in types, where it is on file for a person blocked from registering
 * (docs/design.md EVT-4, EVT-21, SEC-14): buying seats, with an event walk-in code as without, and joining
 * a waitlist are refused in the same words and nothing more, nothing is written, the address is counted
 * still, and the worker emails the blocked person at that address once a day. An address on file and not
 * blocked, and one on file for nobody, register as ever, and no email goes where nothing was refused.
 */
final class BlockedAddressTest extends BlockedRegisteringTestCase
{
    public function test_an_address_of_a_blocked_person_is_refused_in_the_same_words_writing_nothing_and_counted_still(): void
    {
        $member = $this->member();
        $block = $this->block($member);
        $address = $this->addressOf($member);
        $counted = $this->countingTargets();
        $event = $this->openClass(seats: 5);
        $full = $this->fullClass()[0];

        $bought = $this->buy($event, $this->nonmember(['email' => strtoupper($address)]));
        $joined = $this->join($full, ['email' => $address, 'quantity' => 1]);

        $this->assertRefused($bought);
        $this->assertRefused($joined);
        $this->assertSame(0, $this->stored(Purchase::class)->where('subject_reference', $event->public_id)->count(), 'Nothing is held.');
        $this->assertSame(0, $this->stored(EventWaitlistEntry::class)->where('event_id', $full->id)->where('address', $address)->count());
        $fingerprint = RateLimitTarget::typedAddress($address, $this->app->make(AddressFingerprints::class))->subject;
        $this->assertSame([$fingerprint, $fingerprint], $counted->subjects, 'Each call counts the address typed.');

        $this->assertSame(2, $this->workBlockedNotices());

        $sent = $this->sentTo($member);
        $this->assertCount(2, $sent, 'Each call hands it over, under one cause.');
        $this->assertSame($address, $sent[0]['target']->recipient->email);
        $this->assertSame(['day' => $this->dayOf($block)], $sent[0]['target']->parameters);
        $this->assertCount(1, array_unique(array_column($sent, 'origin')), 'One cause on one day, so the notifier sends it once.');
        $this->travelTo(now()->addDay());
        $this->buy($event, $this->nonmember(['email' => $address]));
        $this->workBlockedNotices();
        $this->assertCount(2, array_unique(array_column($this->sentTo($member), 'origin')), 'A new day is a new cause.');
    }

    public function test_an_event_walk_in_code_used_without_signing_in_meets_the_same_check(): void
    {
        $member = $this->member();
        $this->block($member);
        $event = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);

        $this->assertRefused($this->buyWith($event, $code, more: ['email' => $this->addressOf($member)]));

        $this->buyWith($event, $code)->assertStatus(201);
    }

    public function test_an_address_on_file_and_not_blocked_and_one_on_file_for_nobody_register_and_are_sent_nothing_of_a_block(): void
    {
        $member = $this->member();
        $this->block($member, 'pending');
        $event = $this->openClass(seats: 5);

        $this->buy($event, $this->nonmember(['email' => $this->addressOf($member)]))->assertStatus(201);
        $this->buy($event, $this->nonmember())->assertStatus(201);
        $this->join($this->fullClass()[0], $this->visitor())->assertStatus(201);

        $this->assertSame(0, $this->workBlockedNotices(), 'Nothing was refused, so no email is pushed.');
        $this->assertSame([], $this->sentTo($member));
    }

    /**
     * Hold an answer to the refusal of an address: 422 with these words and nothing more.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function assertRefused(TestResponse $response): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(['code' => 'emailRefused', 'message' => self::ADDRESS_WORDS, 'devMessage' => self::ADDRESS_WORDS, 'fields' => ['email' => self::ADDRESS_WORDS]], $response->json('error'));
    }

    /**
     * The address a person signs in with.
     *
     * @param  Person  $person  The person.
     */
    private function addressOf(Person $person): string
    {
        $address = $this->app->make(SignInAddresses::class)->of($person)?->value;
        $this->assertIsString($address);

        return $address;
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
        $this->app->instance(TargetLimit::class, $counting);

        return $counting;
    }
}
