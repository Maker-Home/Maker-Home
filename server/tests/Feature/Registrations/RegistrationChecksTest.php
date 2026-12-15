<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\RegistrationState;
use App\Enums\Sessions\SessionPriceFor;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Agreements\AgreementSignature;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Programs\Programs;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Memberships\NewMembership;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationsMade;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;

/**
 * The checks of registering, in their order (docs/design.md EVT-3, EVT-12, AGE-6, AGR-4; proposals N5 and
 * N6 of the plan): the age line is read on the day the session starts, so a person one day too young then is
 * refused and one whose birthday falls before it is not; a person whose age comes with a guardian comes
 * with one registered in the same call, each taking a seat on one invoice; not having signed the agreement
 * holds nobody back, nothing is signed by registering, and the old field that signed it is refused; a member in grace pays the member's price, and a lapsed one is answered as the audience
 * rules; a member whose first term waits for a program registers as a member and is in no other member set; nobody registers twice; and each refusal names what is missing.
 */
final class RegistrationChecksTest extends RegistrationsTestCase
{
    public function test_a_change_to_a_programs_rule_holds_for_its_classes_at_once_and_a_registration_made_before_it_stands(): void
    {
        $program = $this->ground->membersProgram($this->money(0), seats: 5);
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $program, $this->at(10));
        $before = $this->registrations->registered($session, $this->member())->registrations[0];
        $record = $this->app->make(Programs::class)->record($program->id);
        $this->assertNotNull($record);

        $changed = $this->app->make(Programs::class)->change($record, new ProgramChange(null, null, null, false, null, false, null,
            [['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 18, 'line' => AgeLine::NotAtAll]], ProgramAudience::Members));
        $this->assertNotInstanceOf(Refusal::class, $changed);
        $refused = $this->registrations->attempt($session, $this->member());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('ageLineExcludes', $refused->code->value, 'The class follows its program\'s new line from that moment.');
        $this->assertSame(RegistrationState::Confirmed, $this->stored(Registration::class)->whereKey($before->id)->sole()->state(), 'The seat taken before the change is kept.');
        $this->app->make(Programs::class)->change($record, new ProgramChange(null, null, null, false, null, false, null,
            [['fromAge' => 0, 'line' => AgeLine::NotAtAll]], ProgramAudience::Members));
    }

    public function test_a_person_one_day_too_young_on_the_day_of_the_event_is_refused_and_one_whose_birthday_falls_before_it_is_not(): void
    {
        $start = $this->at(10);
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $start);
        $day = CarbonImmutable::instance($start)->startOfDay();
        $tooYoung = $this->bornOn($day->subYears(16)->addDay()->toDateTimeImmutable());
        $oldEnough = $this->bornOn($day->subYears(16)->subDay()->toDateTimeImmutable());

        $refused = $this->registrations->attempt($session, $tooYoung);
        $made = $this->registrations->attempt($session, $oldEnough);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('ageLineExcludes', $refused->code->value);
        $this->assertSame('This event is not open to people of your age on the day it starts.', $refused->message);
        $this->assertInstanceOf(RegistrationsMade::class, $made, 'Fifteen today, sixteen on the day the event starts.');
    }

    public function test_a_child_whose_age_comes_with_a_guardian_is_refused_alone_and_registered_with_the_guardian_on_one_invoice(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(12), true);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(12);

        $alone = $this->registrations->attempt($session, $child);
        $this->assertInstanceOf(Refusal::class, $alone);
        $this->assertSame('guardianNeeded', $alone->code->value);

        $made = $this->registrations->registered($session, $guardian, [$child]);

        $this->assertCount(2, $made->registrations);
        $this->assertSame([$guardian->id, $child->id], array_map(static fn (Registration $registration): int => $registration->person_id, $made->registrations));
        $this->assertSame($guardian->id, $made->registrations[1]->registered_by_person_id);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$guardian->id, $child->id])->count(), 'Neither has signed, and neither is held back.');
    }

    public function test_a_person_who_has_not_signed_the_agreement_registers_and_pays_and_registering_signs_nothing(): void
    {
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        $this->savedFake($member, $this->plugin);
        [, $as] = $this->signedIn(person: $member);
        $session = $this->membersClass(price: 2500);
        $path = '/api/v1/people/'.$member->public_id.'/registrations';

        $this->callOperation('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member), 'placeAgreement' => ['versionNumber' => 1, 'nameAsSigned' => 'Example Person']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->count(), 'The old field registers nothing.');
        $made = $this->callOperation('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], $as)->assertStatus(201)
            ->assertJsonPath('registrations.0.state', 'awaitingPayment');
        $this->work();

        $this->assertSame(RegistrationState::Confirmed, $this->stored(Registration::class)->where('public_id', $made->json('registrations.0.id'))->sole()->state(), 'The payment confirms it, signed or not.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $member->id)->count(), 'Registering signs nothing.');
    }

    public function test_an_event_whose_place_lists_no_agreement_asks_none_and_takes_the_registration(): void
    {
        $this->ground->relist();
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        $this->savedFake($member, $this->plugin, 'succeeded');
        $session = $this->membersClass();

        $made = $this->registrations->attempt($session, $member);

        $this->assertNotInstanceOf(Refusal::class, $made, 'Nothing is refused for an agreement nobody listed.');
        $this->assertSame([], $this->app->make(RegistrationChecks::class)->toSign($session, $member));
    }

    public function test_a_member_in_grace_pays_the_members_price_and_a_lapsed_one_is_answered_as_the_audience_rules(): void
    {
        $grace = $this->holderOf($this->fixture->inGrace());
        $lapsed = $this->holderOf($this->fixture->lapsed());
        foreach ([$grace, $lapsed] as $person) {
            $this->savedFake($person, $this->plugin);
            $this->signAgreement($person);
        }

        $inGrace = $this->registrations->registered($this->membersClass(price: 2500), $grace);
        $refused = $this->registrations->attempt($this->membersClass(), $lapsed);
        $public = $this->registrations->registered($this->twoPriceClass(member: 3000, nonmember: 4500, materials: 0), $lapsed);

        $this->assertSame(SessionPriceFor::Member, $inGrace->registrations[0]->price_for);
        $this->assertSame(2500, $inGrace->registrations[0]->price_amount);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('audienceExcludes', $refused->code->value);
        $this->assertSame(SessionPriceFor::Nonmember, $public->registrations[0]->price_for);
        $this->assertSame(4500, $public->charge?->amount);
    }

    public function test_a_member_whose_first_term_waits_registers_as_a_member_and_no_other_member_set_holds_them(): void
    {
        $waiting = $this->holderOf($this->fixture->firstTermWaiting());
        $opened = $this->app->make(MembershipRepository::class)->create(new NewMembership($this->people->person(), $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $opened);
        $unpaid = $this->holderOf($opened);
        foreach ([$waiting, $unpaid] as $person) {
            $this->savedFake($person, $this->plugin);
            $this->signAgreement($person);
        }
        $status = $this->app->make(MembershipStatuses::class)->getStatusNow($waiting);
        $this->assertSame([MembershipStatus::Pending, true], [$status->status, $status->firstTermWaits]);

        $membersOnly = $this->registrations->registered($this->membersClass(price: 2500), $waiting);
        $public = $this->registrations->registered($this->twoPriceClass(member: 3000, nonmember: 4500, materials: 0), $waiting);
        $refused = $this->registrations->attempt($this->membersClass(), $unpaid);

        $this->assertSame([SessionPriceFor::Member, 2500], [$membersOnly->registrations[0]->price_for, $membersOnly->registrations[0]->price_amount], 'A class for members, at the member price (EVT-1, MEM-24).');
        $this->assertSame([SessionPriceFor::Member, 3000], [$public->registrations[0]->price_for, $public->charge?->amount]);
        $this->assertSame('audienceExcludes', $this->codeOf($refused), 'Pending and unpaid is no member.');
        $sets = $this->app->make(PeopleSets::class);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $this->assertSame([false, false], [$sets->contains(new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace), $waiting, $now), $sets->contains(new PeopleSetChoice(PeopleSetKey::GoodStanding), $waiting, $now)], 'Every other member set leaves them out until the term starts.');
    }

    public function test_the_checks_refuse_in_their_order_and_nobody_registers_twice(): void
    {
        $member = $this->member();
        $dropIn = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(5), ['registration' => SessionRegistration::None]);
        $session = $this->membersClass();

        $this->assertSame('registrationNotHere', $this->codeOf($this->registrations->attempt($dropIn, $member)));
        $this->registrations->registered($session, $member);
        $twice = $this->registrations->attempt($session, $member);

        $this->assertSame('alreadyRegistered', $this->codeOf($twice));
        $this->assertInstanceOf(Refusal::class, $twice);
        $this->assertSame('You are registered for this event already.', $twice->message);
        $this->assertSame(1, $this->stored(Registration::class)->where('person_id', $member->id)->whereNull('canceled_at')->count());
    }

    /**
     * The person a membership is held by.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }

    /**
     * The code of a refusal, or `registered` for an answer that is not one.
     *
     * @param  RegistrationsMade|Refusal  $result  What registering answered.
     */
    private function codeOf(RegistrationsMade|Refusal $result): string
    {
        return $result instanceof Refusal ? $result->code->value : 'registered';
    }
}
