<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Registrations\RegistrationCanceled;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * A certification on its way counts as held (docs/design.md CERT-5, EVT-12): a person who holds a
 * confirmed seat in an earlier session of the program that grants what a later session's program requires,
 * ending before the later one starts, takes a seat in the later one by every way they come to one, and
 * without that seat is refused `certificationRequired`. A seat that ends too late, one canceled, a
 * canceled class, a place on the earlier waitlist, attendance submitted without the person's completion
 * and another person's seat each count for nothing; completion with the certification earned does count,
 * and so does a chain of three classes. Once the earlier session's attendance is submitted the certification
 * itself answers, so one granted there and since revoked or expired is not passed. The session's answer
 * gives no refusal, and locks no row to give it.
 */
final class CertificationOnItsWayTest extends OnItsWayTestCase
{
    public function test_a_member_registers_for_the_later_class_with_a_seat_in_the_earlier_one_and_is_refused_without(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->register($member, $later, $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id, headers: $as)->assertStatus(200)->assertJsonPath('yours.mayRegister', false)->assertJsonPath('yours.missing.code', 'certificationRequired');

        $this->registrations->registered($earlier, $member);
        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id, headers: $as)->assertStatus(200)->assertJsonPath('yours.mayRegister', true)->assertJsonPath('yours.missing', null);
        $this->register($member, $later, $as)->assertStatus(201)->assertJsonPath('registrations.0.state', 'confirmed');
        $this->assertTrue($this->registrationOf($later, $member)->certification_on_its_way, 'It is marked taken with the certification on its way.');
    }

    public function test_a_purchase_takes_a_seat_with_the_earlier_seat_and_is_refused_when_paid_for_once_it_is_gone(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(3000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->buy($later, [], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $paid = $this->buy($later, [], $as)->assertStatus(201);
        $this->pay((string) $paid->json('purchase.id'), (string) $paid->json('secret'), headers: $as);
        $this->assertTrue($this->registrationOf($later, $member)->certification_on_its_way);

        $other = $this->classOf($this->program(3000, $safety), 11);
        $held = $this->buy($other, [], $as)->assertStatus(201);
        $this->assertInstanceOf(RegistrationCanceled::class, $this->app->make(Registrations::class)->cancel($seat, ActedBy::person($member), true, 'An admin let it go.', true));
        $this->callOperation('POST', '/api/v1/purchases/'.$held->json('purchase.id').'/checkouts', ['secret' => (string) $held->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $held->json('purchase.id'))], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $other->id)->count());
    }

    public function test_a_child_is_judged_by_their_own_seat_and_not_their_guardians(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $as] = $this->signedIn(person: $guardian);
        $this->registrations->registered($earlier, $guardian);

        $this->register($guardian, $later, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.fields', ['attendeeIds.0' => 'Does not hold '.$safety->name.'.']);

        $this->registrations->registered($this->classOf($earlierProgram, 4), $child, [], $guardian);
        $this->register($guardian, $later, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(201);
    }

    public function test_a_waitlist_place_is_joined_and_its_offer_taken_with_the_earlier_seat_and_refused_without(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety, seats: 2), 10);
        $seated = [];
        foreach ([$this->member(), $this->member()] as $person) {
            $this->registrations->registered($earlier, $person);
            $seated[] = $this->registrations->registered($later, $person)->registrations[0];
        }
        $this->work();
        $lost = $this->member();
        [, $asLost] = $this->signedIn(person: $lost);
        $taker = $this->member();
        [, $asTaker] = $this->signedIn(person: $taker);

        $this->join($later, [], $asTaker)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $lostSeat = $this->registrations->registered($earlier, $lost)->registrations[0];
        $this->registrations->registered($earlier, $taker);
        $lostPlace = (string) $this->join($later, [], $asLost)->assertStatus(201)->json('id');
        $place = (string) $this->join($later, [], $asTaker)->assertStatus(201)->json('id');
        $this->assertInstanceOf(RegistrationCanceled::class, $this->app->make(Registrations::class)->cancel($lostSeat, ActedBy::person($lost), true, 'An admin let it go.'));
        foreach ($seated as $registration) {
            $this->cancelOne($registration);
        }
        $this->offerSeats();

        $this->take($lostPlace, $asLost)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->take($place, $asTaker)->assertStatus(201);
    }

    public function test_an_earlier_class_that_ends_after_the_later_one_starts_counts_for_nothing(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->registrations->registered($this->classOf($earlierProgram, 10, 15), $member);

        $this->register($member, $this->classOf($this->program(requires: $safety), 10, 16), $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($member, $this->classOf($this->program(requires: $safety), 10, 19), $as)->assertStatus(201);
    }

    public function test_a_canceled_earlier_registration_or_class_counts_for_nothing(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $canceledSeat = $this->member();
        $canceledSession = $this->member();
        $seat = $this->registrations->registered($this->classOf($earlierProgram, 3), $canceledSeat)->registrations[0];
        $this->registrations->canceled($seat, $canceledSeat);
        $session = $this->classOf($earlierProgram, 4);
        $this->registrations->registered($session, $canceledSession);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is away.'));

        $this->register($canceledSeat, $later, $this->signedIn(person: $canceledSeat)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($canceledSession, $later, $this->signedIn(person: $canceledSession)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_a_place_on_the_earlier_classs_waitlist_counts_for_nothing(): void
    {
        $earlierProgram = $this->program(seats: 1);
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $this->registrations->registered($earlier, $this->member());
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->join($earlier, [], $as)->assertStatus(201);

        $this->register($member, $this->classOf($this->program(requires: $safety), 10), $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_attendance_submitted_without_the_persons_completion_counts_for_nothing_and_with_it_counts(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $missed = $this->member();
        $completed = $this->member();
        $this->registrations->registered($earlier, $missed);
        $seat = $this->registrations->registered($earlier, $completed)->registrations[0];
        $later = $this->classOf($this->program(requires: $safety), 10);
        $this->submit($earlier, [$seat]);

        $this->register($missed, $later, $this->signedIn(person: $missed)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($completed, $later, $this->signedIn(person: $completed)[1])->assertStatus(201);
    }

    public function test_another_persons_seat_counts_for_nothing(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $this->registrations->registered($this->classOf($earlierProgram, 3), $this->member());
        $member = $this->member();

        $this->register($member, $this->classOf($this->program(requires: $safety), 10), $this->signedIn(person: $member)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_a_person_signs_up_for_a_chain_of_three_classes_at_once(): void
    {
        $first = $this->program();
        $one = $this->grants($first);
        $second = $this->program(requires: $one);
        $two = $this->grants($second);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $last = $this->classOf($this->program(requires: $two), 17);

        $this->register($member, $last, $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($member, $this->classOf($first, 3), $as)->assertStatus(201);
        $this->register($member, $this->classOf($second, 10), $as)->assertStatus(201);
        $this->register($member, $last, $as)->assertStatus(201);
    }

    public function test_a_certification_the_earlier_class_granted_and_since_revoked_or_expired_is_not_passed_by_that_class(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram, 10);
        $earlier = $this->classOf($earlierProgram, 3);
        $revoked = $this->member();
        $expired = $this->member();
        $seats = [$this->registrations->registered($earlier, $revoked)->registrations[0], $this->registrations->registered($earlier, $expired)->registrations[0]];
        $laterProgram = $this->program(requires: $safety);
        $later = $this->classOf($laterProgram, 60);
        $this->submit($earlier, $seats);

        $this->revoke($revoked, $safety);
        $this->register($revoked, $later, $this->signedIn(person: $revoked)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');

        $this->travelTo(CarbonImmutable::instance($this->at(25)));
        $this->register($expired, $later, $this->signedIn(person: $expired)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_the_events_read_locks_no_row_where_a_certification_is_on_its_way(): void
    {
        $earlierProgram = $this->program();
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(requires: $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->registrations->registered($earlier, $member);
        $locking = [];
        DB::listen(static function (QueryExecuted $query) use (&$locking): void {
            if (preg_match('/\bfor (share|update)\b/i', $query->sql) === 1 && str_contains($query->sql, 'registrations')) {
                $locking[] = $query->sql;
            }
        });

        $this->callOperation('GET', '/api/v1/sessions/'.$later->public_id, headers: $as)->assertStatus(200)->assertJsonPath('yours.mayRegister', true);

        $this->assertSame([], $locking, 'The read takes no lock on a registration.');
    }

    /**
     * Take a place's offered seat as the person signed in.
     *
     * @param  string  $placeId  The place's id.
     * @param  array<string, string>  $as  Their headers.
     * @return TestResponse<Response>
     */
    private function take(string $placeId, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$placeId.'/purchases', [], [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value]);
    }
}
