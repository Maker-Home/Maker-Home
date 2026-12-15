<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Registrations\Registration as RegistrationResource;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;

/**
 * A seat a purchase took (docs/design.md EVT-8, EVT-6): it was taken when the purchase was opened, so a
 * purchase opened before a move and paid after it is refunded in full until the session, as moved, starts,
 * and one opened after the move has the session's own terms. What the registration answers is what its
 * cancel gives back.
 */
final class RefundAfterMovePurchaseTest extends SessionPurchasesTestCase
{
    public function test_a_purchase_opened_before_the_move_and_paid_after_it_is_refunded_in_full_and_one_opened_after_has_the_events_terms(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 60);
        $session = $this->openClass();
        $before = $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addMinute());
        // Moved to start within a day, so the session's own deadline has passed already.
        $start = CarbonImmutable::now()->addHours(20)->startOfMinute();
        $this->move($session, $start);
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $after = $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->pay((string) $before->json('purchase.id'), (string) $before->json('secret'));
        $this->pay((string) $after->json('purchase.id'), (string) $after->json('secret'));
        $openedBefore = $this->registrationOf((string) $before->json('purchase.id'));
        $openedAfter = $this->registrationOf((string) $after->json('purchase.id'));

        $this->assertEquals($start->toDateTimeImmutable(), $this->getResource($openedBefore)->fullRefundUntil, 'Opened before the move.');
        $this->assertEquals($start->subHours(24)->toDateTimeImmutable(), $this->getResource($openedAfter)->fullRefundUntil, 'Opened after the move.');
        $this->assertSame(4000, $this->canceled($openedBefore)->refund?->amount);
        $this->assertSame(1600, $this->canceled($openedAfter)->refund?->amount);
    }

    /**
     * Move a session to another start, as an admin does.
     *
     * @param  Session  $session  The session.
     * @param  CarbonImmutable  $start  Its new start.
     */
    private function move(Session $session, CarbonImmutable $start): void
    {
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $moved = $this->app->make(SessionRepository::class)->schedule($stored, SessionSchedule::whole(new SessionTimesInput($start->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable(), [new BookedAreaInput($this->ground->area()->id)]),
            new SessionPlaceInput(SessionPlaceType::Area),
            'The room is being painted',
        ));
        $this->assertInstanceOf(Session::class, $moved);
    }

    /**
     * The registration a purchase made.
     *
     * @param  string  $purchaseId  The purchase's id.
     */
    private function registrationOf(string $purchaseId): Registration
    {
        $registration = $this->stored(Registration::class)->where('purchase_id', $this->purchase($purchaseId)->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);

        return $registration;
    }

    /**
     * A registration as the API answers it.
     *
     * @param  Registration  $registration  The registration.
     */
    private function getResource(Registration $registration): RegistrationResource
    {
        return $this->app->make(RegistrationResources::class)->registrations([$registration])[0];
    }

    /**
     * Its buyer's cancel of a registration.
     *
     * @param  Registration  $registration  The registration.
     */
    private function canceled(Registration $registration): RegistrationCanceled
    {
        $buyer = $this->stored(Person::class)->whereKey($registration->registered_by_person_id)->sole();
        $this->assertInstanceOf(Person::class, $buyer);
        $canceled = $this->app->make(Registrations::class)->cancel($registration, ActedBy::person($buyer), false, 'Canceled at the request of the person registered.');
        $this->assertInstanceOf(RegistrationCanceled::class, $canceled);

        return $canceled;
    }
}
