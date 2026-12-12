<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\KeepIdempotency;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use Illuminate\Support\Facades\DB;

/**
 * The violation types (docs/design.md VIO-1, VIO-12): made, read, changed and retired by an admin with the
 * permission, a name unique among the types not retired, and a change that changes nothing recorded.
 */
final class ViolationTypeOperationsTest extends ViolationsTestCase
{
    public function test_an_admin_makes_reads_changes_and_retires_a_type_and_the_trail_says_who(): void
    {
        $keeper = $this->signedIn($this->staff(self::KEEPER));
        $name = 'Safety '.$this->ids->next()->value;

        $made = $this->callOperation('POST', '/api/v1/violationTypes', ['name' => $name, 'points' => 2, 'countsForDays' => 365], [...$keeper, KeepIdempotency::HEADER => 'type-'.$this->ids->next()->value])
            ->assertStatus(201)->assertJsonPath('name', $name)->assertJsonPath('points', 2)->assertJsonPath('countsForDays', 365)
            ->assertJsonPath('personIsTold', true)->assertJsonPath('description', null)->assertJsonPath('retiredAt', null);
        $path = '/api/v1/violationTypes/'.$made->json('id');
        $this->callOperation('GET', $path, headers: $keeper)->assertStatus(200)->assertJsonPath('name', $name);
        $this->callOperationFromRead('PATCH', $path, ['points' => 3, 'personIsTold' => false, 'usualConsequence' => 'Retake the training.'], $keeper)
            ->assertStatus(200)->assertJsonPath('points', 3)->assertJsonPath('personIsTold', false)->assertJsonPath('usualConsequence', 'Retake the training.');
        $this->callOperationFromRead('DELETE', $path, null, $keeper)->assertStatus(200)->assertJsonPath('retiredAt', fn (mixed $at): bool => is_string($at));
        $this->callOperationFromRead('DELETE', $path, null, $keeper)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRetired');

        $this->assertSame([], array_column((array) $this->callOperation('GET', '/api/v1/violationTypes?limit=200', headers: $keeper)->json('items'), 'id', 'name')[$name] ?? []);
        $this->assertContains($made->json('id'), array_column((array) $this->callOperation('GET', '/api/v1/violationTypes?retired=true&limit=200', headers: $keeper)->json('items'), 'id'));
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'violationType')->where('record_public_id', $made->json('id'))->where('operation_id', 'retireViolationType')->count());
    }

    public function test_a_name_is_unique_among_the_types_not_retired_in_any_case(): void
    {
        $keeper = $this->signedIn($this->staff(self::KEEPER));
        $type = $this->violationType();

        $this->callOperation('POST', '/api/v1/violationTypes', ['name' => strtoupper($type->name), 'points' => 1, 'countsForDays' => 30], [...$keeper, KeepIdempotency::HEADER => 'type-'.$this->ids->next()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'nameTaken');
        $this->callOperationFromRead('DELETE', '/api/v1/violationTypes/'.$type->public_id, null, $keeper)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/violationTypes', ['name' => $type->name, 'points' => 1, 'countsForDays' => 30], [...$keeper, KeepIdempotency::HEADER => 'type-'.$this->ids->next()->value])
            ->assertStatus(201);
    }

    public function test_each_verb_of_the_types_is_refused_without_its_permission(): void
    {
        $type = $this->violationType();
        $path = '/api/v1/violationTypes/'.$type->public_id;
        $calls = [
            'members.violationType.view' => ['GET', '/api/v1/violationTypes', null],
            'members.violationType.create' => ['POST', '/api/v1/violationTypes', ['name' => 'Another '.$this->ids->next()->value, 'points' => 1, 'countsForDays' => 30]],
            'members.violationType.edit' => ['PATCH', $path, ['points' => 5]],
            'members.violationType.delete' => ['DELETE', $path, null],
        ];
        foreach ($calls as $permission => [$method, $uri, $body]) {
            $others = array_values(array_filter(self::KEEPER, static fn (Permission $granted): bool => $granted->value !== $permission));
            $headers = [...$this->signedIn($this->staff($others)), KeepIdempotency::HEADER => 'type-'.$this->ids->next()->value];
            $this->callOperationFromRead($method, $uri, $body, $headers)->assertStatus(403)->assertJsonPath('error.permission', $permission);
        }

        $stored = $this->stored(ViolationType::class)->whereKey($type->id)->sole();
        $this->assertSame([1, null], [$stored->points, $stored->retired_at]);
    }

    public function test_changing_a_type_changes_nothing_recorded(): void
    {
        $type = $this->violationType(2, 30, true);
        $violation = $this->violationOf($this->person(), $type);

        $this->callOperationFromRead('PATCH', '/api/v1/violationTypes/'.$type->public_id, ['points' => 9, 'countsForDays' => 900, 'personIsTold' => false], $this->signedIn($this->staff(self::KEEPER)))->assertStatus(200);

        $stored = $this->stored(Violation::class)->whereKey($violation->id)->sole();
        $this->assertSame([2, 30, true], [$stored->points, $stored->counts_for_days, $stored->person_is_told]);
    }
}
