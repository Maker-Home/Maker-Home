<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\NoShow;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Feature\InstructorPay\EarningsTestCase;

/**
 * A class of an Onboarding program runs as any class (docs/design.md EVT-1, EVT-9, EVT-21, INS-3): a person
 * checked in, another marked a no-show, its attendance submitted and its instructor paid by the head leave
 * the same records as a class of a standard program. Only the page its instructors use differs.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class OnboardingSessionRecordsTest extends EarningsTestCase
{
    public function test_an_onboarding_class_through_check_in_a_no_show_submitting_and_pay_by_the_head_ends_with_a_standard_classs_records(): void
    {
        $standard = $this->runClass('standard');
        $onboarding = $this->runClass('onboarding');

        $this->assertSame($standard, $onboarding);
        $this->assertSame(['checkedIn' => 1, 'noShows' => 1, 'submitted' => true, 'attendance' => ['attended', 'noShow'], 'pay' => [1000], 'heads' => [1]], ApiTestCase::withoutTags($standard));
    }

    /**
     * Run one class of a new program of a roster type: one person checked in, one marked a no-show, its
     * attendance submitted by its instructor, who is paid by the head; and what it leaves.
     *
     * @param  string  $rosterType  The program's roster type.
     * @return array{checkedIn: int, noShows: int, submitted: bool, attendance: list<?string>, pay: list<int>, heads: list<?int>}
     */
    private function runClass(string $rosterType): array
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $program = $this->ground->membersProgram($this->money(0), 10);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['rosterType' => $rosterType], $manager)->assertStatus(200)->assertJsonPath('rosterType', $rosterType);
        $session = $this->aClass(programId: $program->id);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'perAttendee', 'amount' => $this->amount(1000)]);
        $came = $this->registered($session);
        $absent = $this->registered($session);
        [, $reader] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsRosterView], person: $this->member(null));
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', $rosterType);

        $this->checkedIn($session, $came);
        $this->travelTo($session->starts_at->addMinutes(10));
        [, $instructor] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$absent->public_id.'/noShow', headers: $instructor)->assertStatus(200);
        $this->travelBack();
        $this->submitLast($session, $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $this->sessionsAdmin())->assertStatus(200)->json('items');
        $earnings = $this->earningsOf($session)[$teacher->id] ?? [];

        return [
            'checkedIn' => $this->stored(CheckIn::class)->whereIn('registration_id', [$came->id, $absent->id])->whereNotNull('checked_in_at')->count(),
            'noShows' => $this->stored(NoShow::class)->whereIn('registration_id', [$came->id, $absent->id])->count(),
            'submitted' => $this->fresh($session)->attendance_submitted_at !== null,
            'attendance' => array_values(array_map(static fn (array $row): ?string => $row['attendance'], $rows)),
            'pay' => array_map(static fn (PersonEarning $line): int => $line->amount, $earnings),
            'heads' => array_map(static fn (PersonEarning $line): ?int => $line->head_count, $earnings),
        ];
    }
}
