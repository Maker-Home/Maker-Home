<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\People\Households;
use App\Enums\Catalogue\Permission;
use App\Enums\NoShows\RegistrationBlockState;
use App\Models\Events\Event;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What a person meets of their no-shows (docs/design.md EVT-21, POR-8): a registration that is a no-show
 * answers its step and why it was excused to its person, a guardian and a caller who reads blocks, and to
 * anyone else who reads it only that it is a no-show;
 * the list of a person's registrations keeps their no-shows or those attended; the person answers until
 * when a block holds, and their warning when read alone; and the person, or their guardian, acknowledges
 * the warning once, which nobody else reaches and which a later step does not take.
 */
final class NoShowAnswersTest extends NoShowsTestCase
{
    public function test_a_no_show_answers_its_step_and_excuse_to_its_person_a_guardian_and_a_reader_of_blocks_and_to_others_only_that_it_is_one(): void
    {
        $person = $this->member();
        ['missed' => $missed, 'attended' => $attended] = $this->missedAndAttended($person);
        $path = '/api/v1/eventRegistrations/'.$missed->public_id;
        [, $own] = $this->signedIn(person: $person);
        [, $blocks] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $other = $this->onTheAccountOf($person);

        $read = $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('noShowExcuse', null);
        $this->assertSame(['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null, 'appeal' => null], ApiTestCase::withoutTags(array_diff_key((array) $read->json('noShow'), ['appealUntil' => true])));
        $this->assertIsString($read->json('noShow.appealUntil'), 'The person is told until when they may appeal.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$attended->public_id, headers: $own)->assertStatus(200)->assertJsonPath('noShow', null);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/noShows', headers: $blocks)->assertStatus(200)->assertJsonPath('items.0.noShow.step', 1);
        $this->callOperation('GET', $path, headers: $other)->assertStatus(200)
            ->assertJsonPath('noShow', ['acknowledgedAt' => null, 'excusedAt' => null])->assertJsonMissingPath('noShowExcuse');
        [$admin, $deciding] = $this->signedIn([Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $this->member(null));
        $read = $this->callOperationFromRead('POST', $path.'/excuseNoShow', ['reason' => 'Was in hospital that day.'], $deciding)->assertStatus(200);

        $read->assertJsonPath('noShowExcuse', ['reason' => 'Was in hospital that day.', 'excusedBy' => ['id' => $admin->public_id, 'name' => $admin->display_name], 'excusedByIntegrationKey' => null])->assertJsonPath('noShow.counts', false);
        $this->assertIsString($read->json('noShow.excusedAt'));
        $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('noShow.counts', false)->assertJsonPath('noShow.step', null)
            ->assertJsonPath('noShowExcuse', ['reason' => 'Was in hospital that day.', 'excusedBy' => ['id' => $admin->public_id, 'name' => $admin->display_name], 'excusedByIntegrationKey' => null]);
        $seen = $this->callOperation('GET', $path, headers: $other)->assertStatus(200)->assertJsonMissingPath('noShowExcuse')->assertJsonMissingPath('noShow.step');
        $this->assertIsString($seen->json('noShow.excusedAt'), 'They still see that it is a no-show, and that it was excused.');

        $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(3));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $childMissed = $this->registrations->registered($class, $child, [], $guardian)->registrations[0];
        $this->submit($class);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$childMissed->public_id, headers: $this->signedIn(person: $guardian)[1])->assertStatus(200)
            ->assertJsonPath('noShow.counts', true)->assertJsonPath('noShow.step', 1);
    }

    public function test_the_list_of_a_persons_registrations_keeps_their_no_shows_or_those_attended_before_the_page_is_cut(): void
    {
        $person = $this->member();
        ['missed' => $missed, 'attended' => $attended] = $this->missedAndAttended($person);
        $later = $this->registered($this->aClass(30), $person);
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/people/'.$person->public_id.'/eventRegistrations';

        $this->assertSame([$missed->public_id], array_column((array) $this->callOperation('GET', $path.'?attendance=noShow&limit=1', headers: $own)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([$attended->public_id], array_column((array) $this->callOperation('GET', $path.'?attendance=attended&limit=1', headers: $own)->assertStatus(200)->json('items'), 'id'));
        $this->assertSame([$missed->public_id, $attended->public_id, $later->public_id], array_column((array) $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', $path.'?attendance=late', headers: $own)->assertStatus(400);
    }

    public function test_the_person_answers_until_when_a_block_holds_and_their_warning_only_when_read_alone(): void
    {
        $person = $this->member();
        ['missed' => $missed, 'class' => $class] = $this->missedAndAttended($person);
        [, $own] = $this->signedIn(person: $person);
        $days = $this->app->make(EventDays::class);
        $meeting = $this->meetings($class)[0];

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200)->assertJsonPath('registrationBlockedUntil', null)
            ->assertJsonPath('noShowWarning.registrationId', $missed->public_id)->assertJsonPath('noShowWarning.event.id', $class->public_id)
            ->assertJsonPath('noShowWarning.event.name', $this->app->make(EventRules::class)->of([$class])[$class->id]->title)->assertJsonPath('noShowWarning.endsOn', $days->dayOf($meeting->ends_at));
        $ends = CarbonImmutable::now()->addDays(30)->startOfSecond();
        $this->approved($person, $missed, CarbonImmutable::now()->subMinute(), $ends);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200)->assertJsonPath('registrationBlockedUntil', $ends->utc()->format('Y-m-d\TH:i:s\Z'));
        [, $admin] = $this->signedIn([Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $row = $this->callOperation('GET', '/api/v1/people?search='.rawurlencode($person->display_name), headers: $admin)->assertStatus(200)->json('items.0');
        $this->assertIsArray($row);
        $this->assertSame($person->public_id, $row['id']);
        $this->assertSame($ends->utc()->format('Y-m-d\TH:i:s\Z'), $row['registrationBlockedUntil']);
        $this->assertArrayNotHasKey('noShowWarning', $row, 'A row of a list leaves the warning out.');
    }

    public function test_the_person_or_their_guardian_acknowledges_a_first_missed_class_once_and_nobody_else_reaches_it(): void
    {
        $person = $this->member();
        ['missed' => $missed] = $this->missedAndAttended($person);
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/eventRegistrations/'.$missed->public_id.'/acknowledgeNoShow';

        $this->callOperationFromRead('POST', $path, headers: $this->signedIn(person: $this->member())[1])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', $path, ['acknowledged' => true], $own)->assertStatus(400);
        $first = $this->callOperationFromRead('POST', $path, headers: $own)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $acknowledgedAt = $first->json('noShow.acknowledgedAt');
        $this->assertIsString($acknowledgedAt);
        $this->travel(5)->minutes();
        $this->callOperationFromRead('POST', $path, headers: $own)->assertStatus(200)->assertJsonPath('noShow.acknowledgedAt', $acknowledgedAt);
        $this->assertSame($person->id, $this->stored(Registration::class)->whereKey($missed->id)->sole()->no_show_acknowledged_by_person_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200)->assertJsonPath('noShowWarning', null);

        $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(3));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $childMissed = $this->registrations->registered($class, $child, [], $guardian)->registrations[0];
        $this->submit($class);
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$childMissed->public_id.'/acknowledgeNoShow', headers: $this->signedIn(person: $guardian)[1])->assertStatus(200);
        $this->assertSame($guardian->id, $this->stored(Registration::class)->whereKey($childMissed->id)->sole()->no_show_acknowledged_by_person_id);
    }

    public function test_a_missed_class_past_the_first_step_is_not_acknowledged(): void
    {
        $person = $this->member();
        $first = $this->aClass(3);
        $second = $this->aClass(10);
        $this->registered($first, $person);
        $again = $this->registered($second, $person);
        $this->submit($first);
        $this->submit($second);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$again->public_id.'/acknowledgeNoShow', headers: $this->signedIn(person: $person)[1])->assertStatus(422)
            ->assertJsonPath('error.code', 'notANoShow')->assertJsonPath('error.message', 'You can\'t acknowledge this class. Only a first missed class is acknowledged.');
        $this->assertNull($this->stored(Registration::class)->whereKey($again->id)->sole()->no_show_acknowledged_at);
    }

    /**
     * The headers of another adult on a family account the person pays for, who reads their registrations.
     *
     * @param  Person  $payer  The person.
     * @return array<string, string>
     */
    private function onTheAccountOf(Person $payer): array
    {
        $adult = $this->people->withSignIn(35);
        $households = $this->app->make(Households::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->add($household, $adult));

        return $this->signedIn(person: $adult)[1];
    }

    /**
     * A person's no-show at one class, and a class they attended, each submitted.
     *
     * @param  Person  $person  The person.
     * @return array{missed: Registration, attended: Registration, class: Event} The no-show, the one attended, and the class missed.
     */
    private function missedAndAttended(Person $person): array
    {
        $class = $this->aClass(3);
        $came = $this->aClass(4);
        $missed = $this->registered($class, $person);
        $attended = $this->registered($came, $person);
        $this->submit($class);
        $meeting = $this->meetings($came)[0];
        $this->travelTo($meeting->starts_at);
        $this->checkIn($came, $attended, $meeting, $this->admin())->assertStatus(201);
        $this->submit($came);

        return ['missed' => $missed, 'attended' => $attended, 'class' => $class];
    }

    /**
     * Record a block approved, as an admin's approval will write it.
     *
     * @param  Person  $person  Whom it blocks.
     * @param  Registration  $registration  The no-show that called for it.
     * @param  CarbonImmutable  $start  When it starts.
     * @param  CarbonImmutable  $end  When it ends.
     */
    private function approved(Person $person, Registration $registration, CarbonImmutable $start, CarbonImmutable $end): void
    {
        $admin = $this->member(null);
        DB::transaction(static function () use ($person, $registration, $start, $end, $admin): void {
            (new RegistrationBlock([
                'person_id' => $person->id,
                'event_registration_id' => $registration->id,
                'state' => RegistrationBlockState::Approved,
                'decided_by_person_id' => $admin->id,
                'decided_at' => CarbonImmutable::now(),
                'days' => (int) $start->diffInDays($end),
                'starts_at' => $start,
                'ends_at' => $end,
            ]))->save();
        });
    }
}
