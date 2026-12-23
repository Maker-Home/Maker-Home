<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Violations\Violation;
use App\Services\Violations\ViolationTypes;
use App\Support\Violations\ViolationPlace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * Recording, reading, changing, withdrawing and reviewing violations, with each refusal, since a violation is personal
 * data and a conduct record (VIO-2, VIO-5, VIO-7, VIO-8, VIO-12).
 */
final class ViolationOperationsTest extends ViolationsTestCase
{
    use CountsStatements;

    public function test_an_admin_records_a_violation_that_keeps_its_types_values_and_the_trail_says_who(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $type = $this->violationType(2, 30);

        $response = $this->callOperation('POST', $this->violationsOf($person), $this->body($type, ['wordsForPerson' => 'Stay with the lathe.', 'links' => ['https://files.example.org/one.jpg']]), $this->signedIn($admin));

        $response->assertStatus(201)->assertJsonPath('personId', $person->public_id)->assertJsonPath('violationType.id', $type->public_id)
            ->assertJsonPath('status', 'counting')->assertJsonPath('points', 2)->assertJsonPath('consequence', 'A word with the steward.')
            ->assertJsonPath('recordedBy.id', $admin->public_id)->assertJsonPath('links', ['https://files.example.org/one.jpg'])->assertJsonPath('files', []);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $stored = $this->stored(Violation::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, 2, 30, true, $admin->id], [$stored->person_id, $stored->points, $stored->counts_for_days, $stored->person_is_told, $stored->recorded_by_person_id]);
        $entry = DB::table('audit_entries')->where('record_type', 'violation')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin->public_id, 'recordViolation', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
        $this->assertSame([['violationId' => $stored->public_id, 'personId' => $person->public_id, 'violationTypeId' => $type->public_id]], $this->announced(HookName::ViolationRecorded));
    }

    public function test_nobody_records_one_on_themselves_and_a_retired_type_or_a_moment_ahead_is_refused(): void
    {
        $admin = $this->staff(self::RECORDER);
        $person = $this->person();
        $type = $this->violationType();
        $retired = $this->violationType();
        $this->asSomeone(fn (): mixed => $this->app->make(ViolationTypes::class)->retire($retired));

        $this->callOperation('POST', $this->violationsOf($admin), $this->body($type), $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('POST', $this->violationsOf($person), $this->body($retired), $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->violationsOf($person), $this->body($type, ['occurredAt' => CarbonImmutable::now()->addDay()->utc()->format('Y-m-d\TH:i:sP')]), $this->signedIn($admin))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['occurredAt']]]);

        $this->assertSame(0, $this->stored(Violation::class)->whereIn('person_id', [$admin->id, $person->id])->count());
    }

    public function test_a_person_reads_their_own_told_violations_with_the_persons_fields_alone(): void
    {
        $person = $this->person();
        $told = $this->violationOf($person, $this->violationType(1, 365, true));
        $this->violationOf($person, $this->violationType(1, 365, false));

        $own = $this->callOperation('GET', $this->violationsOf($person), headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame([$told->public_id], array_column((array) $own->json('items'), 'id'));
        $this->assertSame(['id', 'etag', 'personId', 'violationType', 'occurredAt', 'wordsForPerson', 'status', 'countsUntil', 'withdrawnAt'], array_keys((array) $own->json('items.0')));
        $this->assertSame('Please stay with the lathe.', $own->json('items.0.wordsForPerson'));
        $admin = $this->callOperation('GET', $this->violationsOf($person), headers: $this->signedIn($this->staff(self::RECORDER)))->assertStatus(200);
        $this->assertCount(2, (array) $admin->json('items'));
        $this->assertSame('Left the lathe running unattended.', $admin->json('items.0.happened'));
        $this->callOperation('GET', '/api/v1/violations/'.$told->public_id, headers: $this->signedIn($person))->assertStatus(403)->assertJsonPath('error.permission', 'members.violation.view');
    }

    public function test_a_page_of_four_violations_costs_the_statements_of_one(): void
    {
        $type = $this->violationType();
        $admin = $this->signedIn($this->staff(self::RECORDER));
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/violations?violationTypeId='.$type->public_id, headers: $admin)->assertStatus(200);
        $recorded = fn (): Violation => $this->violationOf($this->person(), $type, 1, new ViolationPlace($this->area()));
        $recorded();
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $recorded();
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four violations, each of a person, a recorder and an area of its own, cost what one does.');
    }

    public function test_a_page_of_a_persons_activity_reads_four_violations_in_the_statements_of_one(): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->staff([...self::RECORDER, Permission::MembersActivityView]));
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=violation&limit='.$limit, headers: $admin)->assertStatus(200)->assertJsonCount($limit, 'items');
        foreach (range(1, 4) as $daysAgo) {
            $this->violationOf($person, $this->violationType(), $daysAgo, new ViolationPlace($this->area()));
        }
        $page(1)();

        $this->assertSame($this->statementCount($page(1)), $this->statementCount($page(4)), 'Four violations, each of a type, a recorder and an area of its own, cost what one does.');
    }

    public function test_an_admin_changes_the_words_and_a_withdrawn_violation_is_changed_no_more(): void
    {
        $admin = $this->signedIn($this->staff(self::BOARD));
        $violation = $this->violationOf($this->person(), $this->violationType());
        $path = '/api/v1/violations/'.$violation->public_id;

        $this->callOperationFromRead('PATCH', $path, ['happened' => 'Left the lathe running twice.', 'consequence' => null], $admin)
            ->assertStatus(200)->assertJsonPath('happened', 'Left the lathe running twice.')->assertJsonPath('consequence', null);
        $this->callOperationFromRead('POST', $path.'/withdraw', ['reason' => 'Recorded on the wrong person.'], $admin)
            ->assertStatus(200)->assertJsonPath('status', 'withdrawn')->assertJsonPath('withdrawReason', 'Recorded on the wrong person.');
        $this->callOperationFromRead('POST', $path.'/withdraw', ['reason' => 'Again.'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'violationWithdrawn');
        $this->callOperationFromRead('PATCH', $path, ['happened' => 'Changed after.'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'violationWithdrawn');
        $this->callOperationFromRead('POST', $path.'/review', ['words' => 'Warned.'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'violationWithdrawn');

        $stored = $this->stored(Violation::class)->whereKey($violation->id)->sole();
        $this->assertSame(['Left the lathe running twice.', 'Recorded on the wrong person.'], [$stored->happened, $stored->withdraw_reason]);
        $this->assertSame(1, count($this->announced(HookName::ViolationWithdrawn)));
    }

    public function test_the_trail_shows_a_changes_words_to_a_reader_of_violations_and_withholds_them_from_anyone_else(): void
    {
        $violation = $this->violationOf($this->person(), $this->violationType());
        $this->callOperationFromRead('PATCH', '/api/v1/violations/'.$violation->public_id, ['happened' => 'Left the lathe running twice.'], $this->signedIn($this->staff(self::BOARD)))->assertStatus(200);

        $holder = $this->happenedInTrail($violation, [Permission::SystemAuditEntryView, Permission::MembersViolationView]);
        $other = $this->happenedInTrail($violation, [Permission::SystemAuditEntryView, Permission::MembersPersonView]);

        $this->assertSame(['Left the lathe running unattended.', 'Left the lathe running twice.'], [$holder['before'], $holder['after']]);
        $this->assertSame(['sensitive', null, null], [$other['auditClass'], $other['before'], $other['after']], 'The line names the field without its values.');
    }

    public function test_the_board_reviews_a_counting_violation_once(): void
    {
        $board = $this->staff(self::BOARD);
        $violation = $this->violationOf($this->person(), $this->violationType(1, 10));
        $path = '/api/v1/violations/'.$violation->public_id;

        $this->callOperationFromRead('POST', $path.'/review', ['words' => 'Spoke with the person; no further act.'], $this->signedIn($board))
            ->assertStatus(200)->assertJsonPath('review.words', 'Spoke with the person; no further act.')->assertJsonPath('review.reviewedBy.id', $board->public_id);
        $this->callOperationFromRead('POST', $path.'/review', ['words' => 'Again.'], $this->signedIn($board))->assertStatus(409)->assertJsonPath('error.code', 'alreadyReviewed');
        $expired = $this->violationOf($this->person(), $this->violationType(1, 10), 20);
        $this->callOperationFromRead('POST', '/api/v1/violations/'.$expired->public_id.'/review', ['words' => 'Late.'], $this->signedIn($board))
            ->assertStatus(409)->assertJsonPath('error.code', 'violationNotCounting');

        $this->assertSame(1, count($this->announced(HookName::ViolationReviewed)));
    }

    public function test_the_list_filters_by_type_and_status_and_steps_by_neighbors(): void
    {
        $admin = $this->signedIn($this->staff(self::RECORDER));
        $person = $this->person();
        $type = $this->violationType(1, 10);
        $counting = $this->violationOf($person, $type, 1);
        $expired = $this->violationOf($person, $type, 20);

        $list = $this->callOperation('GET', '/api/v1/violations?violationTypeId='.$type->public_id, headers: $admin)->assertStatus(200);
        $this->assertSame([$counting->public_id, $expired->public_id], array_column((array) $list->json('items'), 'id'));
        $this->assertSame([$expired->public_id], array_column((array) $this->callOperation('GET', '/api/v1/violations?violationTypeId='.$type->public_id.'&status=expired', headers: $admin)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/violations/'.$counting->public_id.'/neighbors?violationTypeId='.$type->public_id, headers: $admin)
            ->assertStatus(200)->assertJsonPath('next.id', $expired->public_id)->assertJsonPath('previous', null);
    }

    /**
     * The change of what happened in a violation's latest audit entry, as the trail gives it to a reader who
     * holds some permissions.
     *
     * @param  Violation  $violation  The violation.
     * @param  list<Permission>  $permissions  What the reader holds.
     * @return array{field: string, auditClass: string, before: mixed, after: mixed}
     */
    private function happenedInTrail(Violation $violation, array $permissions): array
    {
        /** @var list<array{changes: list<array{field: string, auditClass: string, before: mixed, after: mixed}>}> $items */
        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType=violation&recordId='.$violation->public_id, headers: $this->signedIn($this->staff($permissions)))->assertStatus(200)->json('items');

        return array_values(array_filter($items[0]['changes'], static fn (array $change): bool => $change['field'] === 'happened'))[0];
    }
}
