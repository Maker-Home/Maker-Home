<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;

/**
 * The search source of the programs part (docs/design.md ADM-13, D212), through the whole API layer and the
 * real records: only an admin who may see them finds them, one retired is past, and the copy follows each
 * change.
 */
final class ProgramsSearchSourceTest extends RealSourcesTestCase
{
    public function test_only_an_admin_who_may_see_the_programs_finds_them_whatever_the_engine_holds(): void
    {
        [, $member] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $admin] = $this->signedIn([Permission::EventsProgramView]);
        $word = $this->word();
        $program = $this->ground->membersProgram($this->sessionFixture->money(0));
        $this->drain();
        $this->planted(SearchGroup::Programs, $program->id, ['name' => "Program {$word}", 'description' => '']);

        foreach ([$member, $narrowAdmin] as $caller) {
            $this->assertFindsNothing($word, $caller, SearchGroup::Programs);
        }
        $this->assertSame([$program->id], $this->foundIn($word, $admin, SearchGroup::Programs));
        $this->assertSame($program->name, $this->lines(SearchGroup::Programs, $word, $admin)->assertStatus(200)->json('items.0.title.text'), 'A line is drawn from the record, never from the copy.');
    }

    public function test_a_program_retired_is_past_and_a_program_is_found_by_its_description(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $word = $this->word();
        $offered = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => "Lathe {$word} one"], [...$admin, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $retired = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => "Lathe {$word} {$word} two"], [...$admin, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $about = $this->word();
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$offered, ['description' => "Turning {$about}.\n"], $admin)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$retired, null, $admin)->assertSuccessful();
        $this->drain();

        $programs = $this->lines(SearchGroup::Programs, $word, $admin)->assertStatus(200);

        // The retired program's name holds the words twice, so the engine ranks it first: the test fixes the
        // order of the hits, and the lines keep it.
        $this->assertSame([$retired, $offered], array_column((array) $programs->json('items'), 'id'), 'The lines keep the order of the hits.');
        $this->assertSame([$retired => true, $offered => false], array_column((array) $programs->json('items'), 'past', 'id'), 'The retired one is past, so it is drawn greyed and last.');
        $this->assertSame(['Retired', null], array_map(static fn (array $line): mixed => $line['detail']['text'] ?? null, (array) $programs->json('items')));
        $this->assertSame([$offered], $this->foundIn($about, $admin, SearchGroup::Programs));
        foreach ([$offered, $retired] as $id) {
            $this->assertHeldAsRebuilt(SearchGroup::Programs, (string) $id);
        }
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $few = $this->word();
        $many = $this->word();
        foreach (['Few '.$few => 2, 'Many '.$many => 6] as $stem => $count) {
            foreach (range(1, $count) as $n) {
                $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => "{$stem} {$n}"], [...$admin, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201);
            }
        }
        $this->drain();
        $this->lines(SearchGroup::Programs, $few, $admin)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Programs, $few, $admin)->assertStatus(200)->json('items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Programs, $many, $admin)->assertStatus(200)->json('items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
    }
}
