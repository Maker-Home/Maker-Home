<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * A walk-in's payment never holds the instructor up (docs/design.md EVT-40, EVT-10, EVT-9): attendance is
 * submitted while a person is paying with a walk-in code. A checkout still open then is not
 * finished afterwards and charges nothing. A charge ordered before the submission that settles afterwards
 * confirms its registration, which is no no-show, since it was on no roster while attendance was taken,
 * and an admin who manages sessions checks the person in afterwards.
 */
final class WalkInSubmissionTest extends WalkInsTestCase
{
    public function test_submitted_while_a_checkout_with_a_code_is_open_which_is_not_finished_afterwards(): void
    {
        [$session, $teacher] = $this->startedClass();
        $opened = $this->answered($this->buyWith($session, $this->code($session, $teacher)), 201, 'a visitor with the code');
        $begun = $this->answered($this->callOperationFromRead('POST', '/api/v1/purchases/'.$opened->json('purchase.id').'/checkouts', ['secret' => (string) $opened->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $opened->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value]), 201, 'the checkout begun');
        $charges = $this->stored(Charge::class)->count();

        $this->answered($this->submit($session, $teacher), 200, 'a person is paying');

        $finished = $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'));
        $this->assertSame('walkInCodeRefused', $finished->json('error.code'), 'Not finished once attendance is submitted: '.$finished->getContent());
        $this->work();
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged.');
        $this->assertNull($this->purchaseOf($opened)->completed_at);
        $this->assertSame(0, $this->stored(Registration::class)->where('purchase_id', $this->purchaseOf($opened)->id)->count());
        $this->travelBack();
    }

    public function test_a_charge_settled_after_the_submission_confirms_a_seat_that_is_no_no_show_and_an_admin_checks_it_in(): void
    {
        [$session, $teacher, $absent] = $this->startedClass();
        $made = $this->answered($this->registerWith($this->member(), $session, $this->code($session, $teacher)), 201, 'a member by saved method');
        $walkIn = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertNull($walkIn->confirmed_at, 'Paying while attendance is submitted.');

        $this->answered($this->submit($session, $teacher), 200, 'a person is paying');
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $this->work();

        $this->assertNotNull($this->stored(Registration::class)->whereKey($walkIn->id)->sole()->confirmed_at, 'The charge settled confirms the seat.');
        [, $admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->assertSame([$absent->public_id => 'noShow', $walkIn->public_id => null], $this->attendance($session, $admin), 'On no roster while attendance was taken: no no-show.');

        $this->answered($this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['registrationId' => $walkIn->public_id], $admin), 201, 'an admin who manages events checks them in');
        $this->assertSame('attended', $this->attendance($session, $admin)[$walkIn->public_id]);
        $this->travelBack();
    }

    public function test_a_seat_never_confirmed_is_no_no_show_whether_its_charge_hangs_or_fails(): void
    {
        [$session, $teacher] = $this->startedClass();
        $hanging = $this->member('pending');
        $failing = $this->member('neverWorks');
        $made = [];
        foreach (['hangs' => $hanging, 'fails' => $failing] as $case => $member) {
            $made[$case] = [$member, (string) $this->answered($this->registerWith($member, $session, $this->code($session, $teacher)), 201, "a member whose charge {$case}")->json('registrations.0.id')];
        }

        $this->answered($this->submit($session, $teacher), 200, 'two people are paying');
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $this->work();

        foreach ($made as $case => [$member, $registrationId]) {
            $read = $this->answered($this->callOperation('GET', '/api/v1/registrations/'.$registrationId, headers: $this->signedIn(person: $member)[1]), 200, "the person's own read, the charge {$case}");
            $this->assertSame($case === 'hangs' ? 'awaitingPayment' : 'canceled', $read->json('state'), $case);
            $this->assertNull($read->json('attendance'), "Never confirmed, so on no roster: no no-show where the charge {$case}.");
        }
        $this->travelBack();
    }

    /**
     * A class for everyone with a price, its instructor and a registration made before it started, and
     * the clock moved to five minutes after it started.
     *
     * @return array{0: Session, 1: Person, 2: Registration}
     */
    private function startedClass(): array
    {
        $session = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $made = $this->answered($this->registerWith($this->member(), $session, null), 201, 'a member before the class');
        $this->work();
        $before = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertNotNull($before->confirmed_at);
        $this->travelTo(CarbonImmutable::instance($session->starts_at)->addMinutes(5));

        return [$session, $teacher, $before];
    }

    /**
     * Submit a session's attendance, under a key of its own.
     *
     * @param  Session  $session  The class.
     * @param  Person  $teacher  Its instructor.
     * @return TestResponse<Response>
     */
    private function submit(Session $session, Person $teacher): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: [...$this->signedIn(person: $teacher)[1], 'Idempotency-Key' => 'submit-'.$this->unknownId()->value]);
    }

    /**
     * Each registration's attendance as the roster reads it, by its id.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  Who reads it.
     * @return array<string, ?string>
     */
    private function attendance(Session $session, array $as): array
    {
        $read = [];
        foreach ((array) $this->answered($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as), 200, 'the roster')->json('items') as $row) {
            $read[(string) $row['id']] = $row['attendance'];
        }

        return $read;
    }
}
