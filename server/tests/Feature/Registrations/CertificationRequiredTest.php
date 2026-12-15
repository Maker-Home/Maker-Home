<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\Programs;
use App\Services\Registrations\WaitlistLinks;
use App\Services\Registrations\WaitlistNotices;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Sessions\ProgramDetails;
use Database\Fixtures\Samples\CertificationSamples;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * What a class's program requires before registering (docs/design.md CERT-5, CERT-6, EVT-4, EVT-6,
 * EVT-31): every way a person comes to hold a seat by their own act is refused, `certificationRequired`
 * naming what they lack, where the person who would hold it does not hold each certification current or
 * due for renewal: a member registering, a nonmember's purchase, a seat bought for a child on record, a
 * waitlist's offer taken, and a held seat when it is paid for or completed. Joining the waitlist asks it
 * too. One expired or revoked does not count, and nor does another person's. An admin's registration is
 * not refused.
 */
final class CertificationRequiredTest extends WaitlistTestCase
{
    public function test_a_member_is_refused_a_seat_without_the_certification_and_registers_once_they_hold_it(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety');
        $session = $this->requiring($this->ground->membersProgram($this->money(2500)), [$safety], members: true);

        $refused = $this->register($member, $session, $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "{$safety->name} is required before registering for this class.")
            ->assertJsonPath('error.certifications', [['id' => $safety->public_id, 'name' => $safety->name]]);
        $this->assertSame("Does not hold {$safety->name}.", $refused->json('error.fields.personId'));
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->count(), 'Nothing is made.');

        $this->hold($member, $safety);
        $this->register($member, $session, $as)->assertStatus(201);
    }

    public function test_an_expired_or_revoked_certification_does_not_count_and_one_due_for_renewal_does(): void
    {
        $monthly = $this->certificationNamed('Resin handling', 30);
        $session = $this->requiring($this->ground->membersProgram($this->money(0), seats: 6), [$monthly], members: true);
        $expired = $this->member();
        $revoked = $this->member();
        $due = $this->member();
        $this->hold($expired, $monthly, -40);
        $this->app->make(CertificationHoldings::class)->revoke($this->hold($revoked, $monthly), ActedBy::system(), 'Left the resin out.');
        $this->hold($due, $monthly, -10);

        $this->register($expired, $session, $this->signedIn(person: $expired)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($revoked, $session, $this->signedIn(person: $revoked)[1])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($due, $session, $this->signedIn(person: $due)[1])->assertStatus(201);
    }

    public function test_a_seat_bought_for_a_child_asks_the_childs_own_certification_and_not_the_buyers(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $as] = $this->signedIn(person: $guardian);
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['woodSafety'][0]);
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety]);
        $this->hold($guardian, $safety);

        $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "{$safety->name} is required before registering for this class, and {$child->display_name} does not hold it.")
            ->assertJsonPath('error.fields', ['personId' => "Does not hold {$safety->name}."]);

        $this->hold($child, $safety);
        $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $as)->assertStatus(201);
    }

    public function test_a_nonmembers_purchase_is_refused_at_a_class_that_requires_a_certification(): void
    {
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety');
        $required = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety]);
        $free = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), []);

        $this->buy($required, $this->nonmember())->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "{$safety->name} is required before registering for this class.");
        $this->buy($free, $this->nonmember())->assertStatus(201);
    }

    public function test_a_held_seat_is_refused_when_it_is_paid_for_once_the_certification_no_longer_counts(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['woodSafety'][0]);
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety]);
        $holding = $this->hold($member, $safety);
        $started = $this->buy($session, [], $as)->assertStatus(201);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Ran the saw without the guard.');

        $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->count());
    }

    public function test_a_waitlist_offer_is_taken_only_by_a_person_who_holds_the_certification(): void
    {
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety');
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [], seats: 1);
        $first = $this->member();
        $this->register($first, $session, $this->signedIn(person: $first)[1])->assertStatus(201);
        $this->work();
        // A visitor joins while the program requires nothing, since joining asks it too.
        $id = (string) $this->join($session, $this->visitor())->assertStatus(201)->json('id');
        $this->requireNow($session, [$safety]);
        $registration = $this->stored(Registration::class)->where('person_id', $first->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $this->cancelOne($registration);
        $this->offerSeats();
        $entry = $this->entry($id);
        $this->sendNotices();
        $token = $this->exchanged($this->secretIn(implode(' ', $this->notifier->to(WaitlistNotices::OFFERED, (string) $entry->address)[0]->values()), WaitlistLinks::PATH));

        $this->callOperation('POST', '/api/v1/sessionWaitlistEntries/'.$id.'/purchases', ['name' => 'Sample Waiting'], [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
    }

    public function test_an_admin_registers_a_person_who_lacks_the_certification(): void
    {
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $member = $this->member();
        $session = $this->requiring($this->ground->membersProgram($this->money(2500)), [$this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety')], members: true);

        $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'Signed off at the machine already.', 'withoutCharge' => true], [...$asAdmin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201);
    }

    public function test_the_calendar_names_what_a_class_requires(): void
    {
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['woodSafety'][0]);
        $dust = $this->certificationNamed('Dust collection');
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety, $dust]);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('requiredCertifications.*.name', [$dust->name, $safety->name]);
    }

    public function test_a_child_registered_with_their_guardian_is_judged_by_their_own_holdings(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        [, $as] = $this->signedIn(person: $guardian);
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['woodSafety'][0]);
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), [$safety]);
        $this->hold($guardian, $safety);

        $this->register($guardian, $session, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "{$safety->name} is required before registering for this class, and {$child->display_name} does not hold it.")
            ->assertJsonPath('error.fields', ['attendeeIds.0' => "Does not hold {$safety->name}."]);
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'Nothing is made.');

        $this->hold($child, $safety);
        $this->register($guardian, $session, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(201);
    }

    public function test_a_person_on_record_takes_an_offer_only_while_holding_the_certification_both_ways(): void
    {
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety');
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [], seats: 2);
        $seated = [$this->registrations->registered($session, $this->member())->registrations[0], $this->registrations->registered($session, $this->member())->registrations[0]];
        $this->work();
        $taker = $this->member();
        [, $asTaker] = $this->signedIn(person: $taker);
        $registrant = $this->member();
        [, $asRegistrant] = $this->signedIn(person: $registrant);
        $place = (string) $this->join($session, [], $asTaker)->assertStatus(201)->json('id');
        $this->join($session, [], $asRegistrant)->assertStatus(201);
        $this->requireNow($session, [$safety]);
        foreach ($seated as $registration) {
            $this->cancelOne($registration);
        }
        $this->offerSeats();

        $this->take($place, $asTaker)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->register($registrant, $session, $asRegistrant)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');

        $this->hold($taker, $safety);
        $this->hold($registrant, $safety);
        $this->take($place, $asTaker)->assertStatus(201);
        $this->register($registrant, $session, $asRegistrant)->assertStatus(201);
    }

    public function test_joining_the_waitlist_of_a_class_asks_what_its_program_requires(): void
    {
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety');
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety], seats: 1);
        $first = $this->member();
        $this->hold($first, $safety);
        $this->register($first, $session, $this->signedIn(person: $first)[1])->assertStatus(201);
        $this->work();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->join($session, $this->visitor())->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired')
            ->assertJsonPath('error.message', "{$safety->name} is required before registering for this class.");
        $this->join($session, [], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');

        $this->hold($member, $safety);
        $this->join($session, [], $as)->assertStatus(201);
    }

    public function test_a_held_seat_is_paid_for_while_the_certification_counts_and_a_free_one_is_refused_completion_after_a_revoke(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $safety = $this->certificationNamed(CertificationSamples::CERTIFICATIONS['woodSafety'][0]);
        $priced = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), [$safety]);
        $free = $this->requiring($this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), [$safety]);
        $holding = $this->hold($member, $safety);

        $paid = $this->buy($priced, [], $as)->assertStatus(201);
        $this->pay((string) $paid->json('purchase.id'), (string) $paid->json('secret'), headers: $as);
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $priced->id)->where('person_id', $member->id)->count(), 'One who still holds it is seated.');

        $held = $this->buy($free, [], $as)->assertStatus(201);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Ran the saw without the guard.');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$held->json('purchase.id').'/complete', ['secret' => (string) $held->json('secret')], [...$as, 'Idempotency-Key' => 'complete-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $free->id)->count());
    }

    public function test_a_purchase_opened_before_the_program_required_anything_is_refused_when_it_is_paid_for(): void
    {
        $session = $this->requiring($this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(500)), []);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->requireNow($session, [$this->certificationNamed(CertificationSamples::CERTIFICATIONS['laserCutter'][0].' safety')]);

        $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'certificationRequired');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());
    }

    /**
     * A certification of a name of the test's own making, granted by hand and not by a program.
     *
     * @param  string  $name  Its name, to which the test adds its own tail.
     * @param  ?int  $validityDays  How long a period lasts; null where it never expires.
     */
    private function certificationNamed(string $name, ?int $validityDays = null): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails($name.' '.bin2hex(random_bytes(3)), '', null, $validityDays, 60, 90, [], null, null));
    }

    /**
     * A published session of a program made to require some certifications, starting ten days from now.
     *
     * @param  ProgramDetails  $details  The program.
     * @param  list<Certification>  $required  What it requires.
     * @param  bool  $members  Whether it is for members.
     * @param  ?int  $seats  Its seats, where the program's are changed.
     */
    private function requiring(ProgramDetails $details, array $required, bool $members = false, ?int $seats = null): Session
    {
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        if ($seats !== null) {
            DB::transaction(static function () use ($program, $seats): void {
                $program->seats = $seats;
                $program->save();
            });
        }
        $this->app->make(ProgramCertifications::class)->setRequired($program, $required);

        return $members
            ? $this->sessions->membersClass($this->ground->area(), $this->category, $details, $this->at(10))
            : $this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
    }

    /**
     * Give a person a certification, its period starting some days from today.
     *
     * @param  Person  $person  Who holds it.
     * @param  Certification  $certification  What.
     * @param  int  $startsIn  The days from today its period starts; negative for before.
     */
    private function hold(Person $person, Certification $certification, int $startsIn = 0): CertificationHolding
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->dayOf(now()->addDays($startsIn))));

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);

        return $holding;
    }

    /**
     * Make what a class's program requires before registering, after the class was made.
     *
     * @param  Session  $session  The class.
     * @param  list<Certification>  $required  What its program requires from now.
     */
    private function requireNow(Session $session, array $required): void
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->sole();
        $this->assertInstanceOf(Program::class, $program);
        $this->app->make(ProgramCertifications::class)->setRequired($program, $required);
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

    /**
     * Register a person for a session as they do it themselves.
     *
     * @param  Person  $person  Who.
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  Their headers.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Session $session, array $as, array $more = []): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $person, $more['attendeeIds'] ?? [], $more['code'] ?? null), ...$more], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }
}
