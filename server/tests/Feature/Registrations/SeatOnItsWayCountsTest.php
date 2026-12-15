<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Registrations\CertificationNotEarnedTaskList;
use App\Services\Sessions\SessionRepository;

/**
 * Which seat in an earlier session counts toward a certification a later session requires (docs/design.md
 * CERT-5, EVT-12): a registration not canceled, paid or not, in a session of the program that grants it,
 * which ends no later than the later session starts, so classes back to back count.
 * A seat whose session ends after the later one starts does not, and the refusal and what the event says is
 * missing say so in the same words. A canceled seat gives nothing, and neither does a seat in a class of
 * a program that does not grant it. An unpaid earlier seat whose charge fails is canceled alone: the later
 * registration, paid, stands with nothing refunded and is an item under Needs Attention from that moment.
 */
final class SeatOnItsWayCountsTest extends OnItsWayTestCase
{
    public function test_a_seat_whose_class_ends_the_moment_the_later_one_starts_counts(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3, 16);
        $later = $this->classOf($this->program(requires: $safety), 3, 18);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->registrations->registered($earlier, $member);

        $this->register($member, $later, $as)->assertStatus(201);
    }

    public function test_a_seat_whose_class_ends_after_the_later_one_starts_does_not_count_and_the_words_say_so(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3, 17);
        $later = $this->classOf($this->program(requires: $safety), 3, 18);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->registrations->registered($earlier, $member);
        $late = 'Your seat in '.$this->app->make(SessionRepository::class)->rulesOf($earlier)->title.' on '.$this->at(3, 17)->format('l, F j').' ends after this class starts, so it does not count.';

        $refused = $this->register($member, $later, $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->assertStringEndsWith($late, (string) $refused->json('error.message'));
        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.missing.code', 'certificationRequired')->assertJsonPath('yours.missing.words', $refused->json('error.message'));
    }

    public function test_an_admins_registration_awaiting_its_invoice_counts(): void
    {
        $earlierProgram = $this->program(2500);
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $held = $this->registrations->byAdmin($earlier, $member, $this->people->withSignIn(), false);
        $this->assertNull($held->confirmed_at, 'The earlier seat waits for its invoice.');

        $this->register($member, $later, $as)->assertStatus(201);
    }

    public function test_a_canceled_seat_and_a_seat_of_another_program_give_nothing(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($this->classOf($earlierProgram, 3), $member)->registrations[0];
        $this->registrations->registered($this->classOf($this->program(), 4), $member);
        $this->cancel($seat, $as)->assertStatus(200);

        $this->register($member, $later, $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_an_earlier_seat_whose_charge_fails_leaves_the_later_one_standing_as_an_item(): void
    {
        $earlierProgram = $this->program(1000);
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member('pending');
        [, $as] = $this->signedIn(person: $member);
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $this->work();
        $this->assertNull($seat->refresh()->confirmed_at, 'The earlier seat waits for its payment.');
        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        foreach (array_keys($this->provider->methods) as $token) {
            $this->provider->methodsNowEnd[$token] = 'succeeded';
        }
        $this->register($member, $later, $as)->assertStatus(201);
        $this->work();
        $resting = $this->registrationOf($later, $member);
        $this->assertNotNull($resting->confirmed_at, 'The later one is paid.');

        $held = $this->provider->charges[$charge->public_id];
        $this->provider->charges[$charge->public_id] = new PaymentCharge($charge->public_id, null, PaymentStatus::Failed, PaymentFailureReason::NeverWorks, $held->amount, now()->toDateTimeImmutable());
        $this->settle();
        $this->work();

        $seat->refresh();
        $this->assertNotNull($seat->canceled_at, 'The earlier seat is canceled when its payment fails.');
        $this->assertNull($resting->refresh()->canceled_at, 'The later one stands.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'Nothing is refunded.');
        $item = $this->app->make(CertificationNotEarnedTaskList::class)->find($resting->publicId());
        $this->assertNotNull($item);
        $this->assertEquals($seat->canceled_at->toDateTimeImmutable(), $item->since);
    }
}
