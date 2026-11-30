<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationLinks;
use App\Support\EventGround\EventTermsSettings;

/**
 * A person's cancel of a registration that later registrations of theirs rest on (docs/design.md CERT-5,
 * EVT-7): refused `registrationsRestOnThis`, naming them, with nothing canceled; sent again with
 * `cancelLater`, it and each that rests on it, down a chain, are canceled in one transaction, each given
 * back by its own event's terms. A payment still going through on a later one refuses the whole cancel.
 * One that nothing rests on is canceled as before, and an admin's cancel cancels the one alone. The answer
 * names each registration canceled with what was given back for each. The link that manages one
 * registration cancels it alone, so it is refused where later ones rest on it. A later seat held unpaid
 * is canceled with the chain, and a guardian cancels a child's chain.
 */
final class CancelWithLaterRegistrationsTest extends OnItsWayTestCase
{
    public function test_a_cancel_that_a_later_registration_rests_on_is_refused_naming_it_and_cancels_nothing(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);
        $resting = $this->registrationOf($later, $member);

        $this->cancel($seat, $as)->assertStatus(409)->assertJsonPath('error.code', 'registrationsRestOnThis')
            ->assertJsonPath('error.heldUp', [['id' => $resting->public_id, 'eventId' => $later->public_id, 'eventTitle' => $this->app->make(EventBook::class)->rulesOf($later)->title, 'startsOn' => $this->at(10)->format('Y-m-d')]]);

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
    }

    public function test_with_cancel_later_a_chain_of_three_is_canceled_together_each_given_back_by_its_own_terms(): void
    {
        $this->settings->set(EventTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, 40);
        $first = $this->course(2500);
        $one = $this->grants($first);
        $second = $this->course(2000, $one);
        $two = $this->grants($second);
        $firstClass = $this->classOf($first, 3);
        // The later classes take a deadline a month before they start, so a cancel now is past it.
        $this->settings->set(EventTermsSettings::CANCEL_HOURS_BEFORE, 24 * 30);
        $secondClass = $this->classOf($second, 10);
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, 0);
        $thirdClass = $this->classOf($this->course(1500, $two), 17);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$firstClass, $secondClass, $thirdClass] as $class) {
            $this->register($member, $class, $as)->assertStatus(201);
            $this->work();
        }
        $seat = $this->registrationOf($firstClass, $member);

        $this->cancel($seat, $as)->assertStatus(409)->assertJsonPath('error.code', 'registrationsRestOnThis')->assertJsonCount(2, 'error.heldUp');
        $this->cancel($seat, $as, ['cancelLater' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonPath('givenBack.amount', 2500)
            ->assertJsonCount(3, 'canceled')
            ->assertJsonPath('canceled.0.registrationId', $seat->public_id)->assertJsonPath('canceled.0.givenBack.amount', 2500)
            ->assertJsonPath('canceled.1.registrationId', $this->registrationOf($secondClass, $member)->public_id)->assertJsonPath('canceled.1.givenBack.amount', 800)
            ->assertJsonPath('canceled.2.registrationId', $this->registrationOf($thirdClass, $member)->public_id)->assertJsonPath('canceled.2.givenBack', null);

        foreach ([$firstClass, $secondClass, $thirdClass] as $class) {
            $this->assertNotNull($this->registrationOf($class, $member)->canceled_at, $class->public_id);
        }
        $amounts = array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('amount')->pluck('amount')->all());
        $this->assertSame([800, 2500], $amounts, 'The first gives back all, the second its forty percent, the third nothing.');
    }

    public function test_a_payment_going_through_on_a_later_registration_refuses_the_whole_cancel(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(2500, $safety), 10);
        $member = $this->member('pending');
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);

        $this->cancel($seat, $as, ['cancelLater' => true])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
    }

    public function test_a_registration_nothing_rests_on_is_canceled_as_before_and_an_admins_cancel_cancels_the_one(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $alone = $this->registrations->registered($this->classOf($this->course(), 4), $member)->registrations[0];
        $seat = $this->registrations->registered($this->classOf($earlierCourse, 3), $member)->registrations[0];
        $this->register($member, $later, $as)->assertStatus(201);
        [, $asAdmin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);

        $this->cancel($alone, $as, ['cancelLater' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
        $this->cancel($seat, $asAdmin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertNull($this->registrationOf($later, $member)->canceled_at, 'An admin\'s cancel cancels nothing else.');
    }

    public function test_the_link_that_manages_one_registration_cancels_it_alone_and_is_refused_where_later_ones_rest_on_it(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        // A link that manages a registration is made for one a purchase or an admin made.
        $seat = $this->registrations->byAdmin($earlier, $member, $this->people->withSignIn());
        $this->register($member, $later, $as)->assertStatus(201);
        $link = (string) $this->app->make(RegistrationLinks::class)->manageLink($seat);
        $token = $this->exchanged($this->secretIn($link, RegistrationLinks::MANAGE_PATH));

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$seat->public_id, headers: $token)->assertStatus(200)->assertJsonPath('heldUp.0.event.id', $later->public_id);
        foreach ([[], ['cancelLater' => true]] as $body) {
            $this->cancel($seat, $token, $body)->assertStatus(409)->assertJsonPath('error.code', 'registrationsRestOnThis')->assertJsonPath('error.heldUp.0.eventId', $later->public_id);
        }

        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->whereNotNull('canceled_at')->count(), 'Nothing is canceled.');
        $this->cancel($seat, $as, ['cancelLater' => true])->assertStatus(200)->assertJsonCount(2, 'canceled');
    }

    public function test_cancel_later_cancels_a_later_registration_held_unpaid_and_a_guardians_cancel_cancels_a_childs_chain(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(2500, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $held = $this->registrations->byAdmin($later, $member, $this->people->withSignIn(), false);
        $this->assertNull($held->confirmed_at, 'The later seat is held, its invoice not paid, and nothing charged.');

        $this->cancel($seat, $as, ['cancelLater' => true])->assertStatus(200)->assertJsonPath('canceled.1.registrationId', $held->public_id)->assertJsonPath('canceled.1.givenBack', null);
        $this->assertNotNull($this->registrationOf($later, $member)->canceled_at);

        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        $childSeat = $this->registrations->registered($this->classOf($earlierCourse, 4), $child, [], $guardian)->registrations[0];
        $childCourse = $this->course(requires: $safety);
        $childLater = $this->classOf($childCourse, 11);
        $this->registrations->registered($childLater, $child, [], $guardian);

        $this->cancel($childSeat, $asGuardian)->assertStatus(409)->assertJsonPath('error.code', 'registrationsRestOnThis');
        $this->cancel($childSeat, $asGuardian, ['cancelLater' => true])->assertStatus(200)->assertJsonPath('registration.state', 'canceled')
            ->assertJsonCount(2, 'canceled')->assertJsonPath('canceled.0.registrationId', $childSeat->public_id)
            ->assertJsonPath('canceled.1.registrationId', $this->registrationOf($childLater, $child)->public_id)->assertJsonPath('canceled.1.eventTitle', $childCourse->name)
            ->assertJsonMissingPath('canceled.1.givenBack');
        $this->assertNotNull($this->registrationOf($childLater, $child)->canceled_at);
    }

    public function test_a_second_earlier_seat_that_gives_the_same_certification_holds_the_later_one_up_alone(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($this->classOf($earlierCourse, 3), $member)->registrations[0];
        $this->registrations->registered($this->classOf($earlierCourse, 4), $member);
        $this->register($member, $later, $as)->assertStatus(201);

        $this->cancel($seat, $as)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertNull($this->registrationOf($later, $member)->canceled_at);
    }
}
