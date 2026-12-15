<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\Programs;
use App\Support\Certifications\CertificationDetails;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only holders of a certification register for its refresher (docs/design.md CERT-7): a person who holds
 * it current, due for renewal, or expired and not yet lapsed takes a seat at a class of its refresher
 * program; a person who holds none, or one that has lapsed, is refused `certificationRequired`, told to
 * take the program that grants it, and a child a guardian registers is named. An admin's registration is not refused, and an attendee typed, who is
 * nobody on record, holds nothing and is refused at a purchase.
 */
final class RefresherHoldersTest extends WaitlistTestCase
{
    public function test_a_current_holder_registers_for_the_refresher(): void
    {
        ['certification' => $certification, 'event' => $session] = $this->refresher();
        $member = $this->member();
        $this->hold($member, $certification, 0);

        $this->register($member, $session, $this->signedIn(person: $member)[1])->assertStatus(201);
    }

    public function test_a_holder_expired_and_not_yet_lapsed_registers_for_the_refresher(): void
    {
        ['certification' => $certification, 'event' => $session] = $this->refresher();
        $member = $this->member();
        // Thirty days a period, so it expired ten days ago and lapses thirty days after expiry.
        $this->hold($member, $certification, -40);

        $this->register($member, $session, $this->signedIn(person: $member)[1])->assertStatus(201);
    }

    public function test_a_person_who_never_held_it_is_refused_and_told_to_take_the_program_that_grants_it(): void
    {
        ['certification' => $certification, 'event' => $session, 'granting' => $granting] = $this->refresher();
        $member = $this->member();

        $refused = $this->register($member, $session, $this->signedIn(person: $member)[1])->assertStatus(422)
            ->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "Only people who hold {$certification->name} can take its refresher. Take {$granting->name} instead.")
            ->assertJsonPath('error.certifications', [['id' => $certification->public_id, 'name' => $certification->name]]);
        $this->assertSame('Does not hold the certification this refreshes.', $refused->json('error.fields.personId'));
    }

    public function test_a_child_registered_by_their_guardian_is_refused_by_name_without_it(): void
    {
        ['certification' => $certification, 'event' => $session, 'granting' => $granting] = $this->refresher();
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->hold($guardian, $certification, 0);

        $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $this->signedIn(person: $guardian)[1])->assertStatus(422)
            ->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "Only people who hold {$certification->name} can take its refresher, and {$child->display_name} does not hold it. Register them for {$granting->name} instead.");
    }

    public function test_a_lapsed_holding_is_refused(): void
    {
        ['certification' => $certification, 'event' => $session] = $this->refresher();
        $member = $this->member();
        // Expired forty days ago, past the thirty it can still be renewed.
        $this->hold($member, $certification, -70);

        $this->register($member, $session, $this->signedIn(person: $member)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_an_admin_registers_a_person_who_does_not_hold_it(): void
    {
        ['event' => $session] = $this->refresher();
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $member = $this->member();

        $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'Holds it from elsewhere.', 'withoutCharge' => true], [...$asAdmin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201);
    }

    public function test_an_attendee_typed_is_refused_at_a_purchase(): void
    {
        ['certification' => $certification, 'event' => $session] = $this->refresher();

        $this->buy($session, $this->nonmember())->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.certifications', [['id' => $certification->public_id, 'name' => $certification->name]]);
    }

    /**
     * A certification thirty days a period, renewable thirty days after expiry, granted by one program and
     * renewed by its refresher, with a published session of the refresher ten days from now.
     *
     * @return array{certification: Certification, event: Session, granting: Program}
     */
    private function refresher(): array
    {
        $programs = $this->app->make(Programs::class);
        $granting = $programs->record($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(0))->id);
        $details = $this->ground->twoPriceProgram($this->money(1000), $this->money(1500), $this->money(0));
        $refresherProgram = $programs->record($details->id);
        $this->assertInstanceOf(Program::class, $granting);
        $this->assertInstanceOf(Program::class, $refresherProgram);
        $certification = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample refreshed '.bin2hex(random_bytes(3)), '', null, 30, 30, 30, [RenewalMethod::RefresherProgram], $granting, $refresherProgram));

        return ['certification' => $certification, 'event' => $this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10)), 'granting' => $granting];
    }

    /**
     * Give a person a certification, its period starting some days from today.
     *
     * @param  Person  $person  Who holds it.
     * @param  Certification  $certification  What.
     * @param  int  $startsIn  The days from today its period starts; negative for before.
     */
    private function hold(Person $person, Certification $certification, int $startsIn): void
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->dayOf(now()->addDays($startsIn))));
    }

    /**
     * Register a person for a session as they do it themselves.
     *
     * @param  Person  $person  Who.
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  Their headers.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Session $session, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $person)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }
}
