<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The search source of the programs part (docs/design.md ADM-13, D212, EVT-17), through the whole API layer
 * and the real records: an admin who may see the programs finds every one, and one retired is past; anyone
 * else signed in finds the classes not retired, by name and by description; a caller with no person finds
 * nothing; and the copy follows each change.
 */
final class ProgramsSearchSourceTest extends RealSourcesTestCase
{
    public function test_a_member_and_a_nonmember_find_a_class_not_retired_by_name_and_description_and_no_retired_class_nor_event(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete]);
        $word = $this->word();
        $about = $this->word();
        $offered = $this->program($admin, 'class', "Lathe {$word} offered", "Turning {$about}.\n");
        $retired = $this->program($admin, 'class', "Lathe {$word} retired", "Turning {$about}.\n");
        $event = $this->program($admin, 'event', "Lathe {$word} social", "Turning {$about}.\n");
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$retired, null, $admin)->assertSuccessful();
        $this->drain();
        $holder = $this->people->person();
        $this->fixture->inGoodStanding(null, $holder);
        [, $member] = $this->signedIn(person: $holder);
        [, $nonmember] = $this->signedIn();

        foreach ([$member, $nonmember] as $caller) {
            $this->assertSame([$offered], $this->foundIn($word, $caller, SearchGroup::Programs));
            $this->assertSame([$offered], $this->foundIn($about, $caller, SearchGroup::Programs));
            $line = $this->lines(SearchGroup::Programs, $word, $caller)->assertStatus(200);
            $this->assertSame([$offered], array_column((array) $line->json('items'), 'id'));
            $this->assertSame("Lathe {$word} offered", $line->json('items.0.title.text'));
            $this->assertFalse($line->json('items.0.past'));
        }
        $this->assertEqualsCanonicalizing([$offered, $retired, $event], $this->foundIn($word, $admin, SearchGroup::Programs));
    }

    public function test_a_caller_with_no_person_finds_no_program_whatever_the_engine_holds(): void
    {
        $program = $this->ground->membersProgram($this->sessionFixture->money(0));
        $this->drain();
        $word = $this->word();
        $this->planted(SearchGroup::Programs, $program->id, ['name' => "Program {$word}", 'description' => '', 'type' => 'class', 'retired' => false]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::SystemSearchView, Permission::EventsSessionView]));
        [, $admin] = $this->signedIn([Permission::EventsProgramView]);
        [, $member] = $this->signedIn();

        $this->assertSame([$program->id], $this->foundIn($word, $member, SearchGroup::Programs), 'The planted copy is found where a person searches.');
        $this->assertSame($program->name, $this->lines(SearchGroup::Programs, $word, $admin)->assertStatus(200)->json('items.0.title.text'), 'A line is drawn from the record, never from the copy.');
        $this->assertSame([], $this->lines(SearchGroup::Programs, $word, $key)->assertStatus(200)->json('items'));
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

    /**
     * A program made through the API, by its id.
     *
     * @param  array<string, string>  $admin  The headers of an admin who makes programs.
     * @param  string  $type  Its type, class or event.
     * @param  string  $name  Its name.
     * @param  string  $description  Its description.
     */
    private function program(array $admin, string $type, string $name, string $description): string
    {
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => $type, 'name' => $name], [...$admin, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$id, ['description' => $description], $admin)->assertStatus(200);

        return $id;
    }
}
