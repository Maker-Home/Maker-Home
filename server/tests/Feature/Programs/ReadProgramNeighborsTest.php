<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * readProgramNeighbors (docs/design.md ADM-1, R526): a program's place in the list of programs under the
 * list's own search, filters and order, as listing the programs gives it to the caller. The programs on
 * either side are those beside it on the list's own pages, by name and by the last session either way, a
 * tie of programs never offered and one of classes that started together broken as the list breaks it; a program the search no
 * longer keeps keeps its place; a caller who reads the programs they can come to steps through those alone,
 * and is refused a program they cannot come to as reading it is; the filters on demand and another person
 * as the instructor are refused as the list refuses them, and counted so, a caller whose powers are not
 * live included; an instructor's id that names nobody lists nothing; and the call is refused with no
 * credential, for an id that names no program and for a field the list does not take.
 */
final class ReadProgramNeighborsTest extends ProgramsTestCase
{
    public function test_the_programs_on_either_side_are_those_beside_it_on_the_lists_own_pages_either_way(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $tail = $this->unknownId()->value;
        foreach (['Delta', 'Alpha', 'Charlie', 'Bravo'] as $name) {
            $this->made("{$name} {$tail}");
        }

        foreach (['name', '-name'] as $sort) {
            $query = http_build_query(['search' => $tail, 'sort' => $sort]);
            $listed = $this->listedIds('/api/v1/programs?'.$query, $as);
            $this->assertCount(4, $listed);
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/programs/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the program at {$place}, {$sort}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the program at {$place}, {$sort}.");
                $this->assertSame([$place + 1, 4, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
            }
        }
        $bravo = $this->stored(Program::class)->where('name', "Bravo {$tail}")->sole();
        $this->assertSame("Alpha {$tail}", $this->callOperation('GET', "/api/v1/programs/{$bravo->public_id}/neighbors?search={$tail}", headers: $as)->json('previous.name'), 'A neighbor is named by its name.');
    }

    public function test_stepping_by_the_last_class_either_way_follows_the_lists_own_pages_across_a_tie(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $tail = $this->unknownId()->value;
        $never = [$this->made("Drawing {$tail}")->public_id, $this->made("Anodizing {$tail}")->public_id];
        $older = $this->made("Brazing {$tail}", offered: true);
        $newer = $this->made("Casting {$tail}", offered: true);
        $together = $this->made("Etching {$tail}", offered: true);
        $sessions = $this->app->make(SessionFixture::class);
        $category = $this->app->make(SetUpForSessions::class)->category();
        $day = CarbonImmutable::now()->utc()->startOfDay();
        $place = new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot');
        $sessions->event('Class', [$category], $place, $day->addDays(1)->setTime(18, 0)->toDateTimeImmutable(), ['programId' => $older->public_id]);
        foreach ([$newer, $together] as $program) {
            $sessions->event('Class', [$category], $place, $day->addDays(3)->setTime(18, 0)->toDateTimeImmutable(), ['programId' => $program->public_id]);
        }
        $this->travel(5)->days();

        foreach (['lastSession', '-lastSession'] as $sort) {
            $query = http_build_query(['search' => $tail, 'sort' => $sort]);
            $listed = $this->listedIds('/api/v1/programs?'.$query, $as);
            $ties = [$never, [$older->public_id], [$newer->public_id, $together->public_id]];
            $groups = $sort === 'lastSession' ? $ties : array_reverse($ties);
            $this->assertEqualsCanonicalizing($groups[0], array_slice($listed, 0, count($groups[0])), "The first of the order, {$sort}.");
            $this->assertEqualsCanonicalizing($groups[2], array_slice($listed, 3), "The last of the order, {$sort}.");
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/programs/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the program at {$place}, {$sort}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the program at {$place}, {$sort}.");
                $this->assertSame([$place + 1, 5, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
            }
        }
    }

    public function test_a_program_the_search_no_longer_keeps_keeps_its_place(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $tail = $this->unknownId()->value;
        $first = $this->made("Lathe kept {$tail}");
        $left = $this->made("Mill {$tail}");
        $last = $this->made("Router kept {$tail}");

        $placed = $this->callOperation('GET', "/api/v1/programs/{$left->public_id}/neighbors?".http_build_query(['search' => "{$tail} kept"]), headers: $as)->assertStatus(200);

        $this->assertSame([$first->public_id, $last->public_id, false, null, 2], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('inList'), $placed->json('place'), $placed->json('totalSize')]);
    }

    public function test_a_nonmember_steps_through_the_programs_they_can_come_to_alone_and_is_refused_one_for_members(): void
    {
        $tail = $this->unknownId()->value;
        $first = $this->made("Alpha {$tail}");
        $members = $this->made("Bravo {$tail}", ProgramAudience::Members);
        $last = $this->made("Charlie {$tail}");
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn();
        $query = 'search='.$tail;

        $placed = $this->callOperation('GET', "/api/v1/programs/{$first->public_id}/neighbors?{$query}", headers: $nonmember)->assertStatus(200);
        $this->assertSame([null, $last->public_id, 1, 2], [$placed->json('previous'), $placed->json('next.id'), $placed->json('place'), $placed->json('totalSize')]);
        $this->callOperation('GET', "/api/v1/programs/{$members->public_id}/neighbors?{$query}", headers: $nonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $byMember = $this->callOperation('GET', "/api/v1/programs/{$members->public_id}/neighbors?{$query}", headers: $member)->assertStatus(200);
        $this->assertSame([$first->public_id, $last->public_id, 2, 3], [$byMember->json('previous.id'), $byMember->json('next.id'), $byMember->json('place'), $byMember->json('totalSize')]);
    }

    public function test_a_filter_on_demand_and_another_person_as_the_instructor_are_refused_as_the_list_refuses_them_and_counted(): void
    {
        $program = $this->made('Guarded '.$this->unknownId()->value);
        $other = $this->people->withSignIn();
        [$self, $member] = $this->signedIn();
        $path = "/api/v1/programs/{$program->public_id}/neighbors";

        foreach (['needsTeacher=true' => Permission::EventsDemandView, 'unmetDemand=false' => Permission::EventsDemandView, 'instructorId='.$other->public_id => Permission::EventsProgramInstructorView] as $filter => $permission) {
            $before = $this->refusalsCounted();
            $this->callOperation('GET', "{$path}?{$filter}", headers: $member)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission->value);
            $this->assertSame($before + 1, $this->refusalsCounted(), $filter);
        }
        $own = $this->callOperation('GET', "{$path}?instructorId={$self->public_id}", headers: $member)->assertStatus(200);
        $this->assertSame([false, 0], [$own->json('inList'), $own->json('totalSize')], 'The caller\'s own person is taken from anyone.');
    }

    public function test_the_filters_are_taken_with_their_permissions_and_refused_while_the_powers_are_not_live(): void
    {
        $tail = $this->unknownId()->value;
        $program = $this->made("Alpha {$tail}");
        $this->made("Bravo {$tail}");
        [$admin, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsDemandView, Permission::EventsProgramInstructorView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        $path = "/api/v1/programs/{$program->public_id}/neighbors?search={$tail}";

        $this->callOperation('GET', "{$path}&needsTeacher=false", headers: $as)->assertStatus(200)->assertJsonPath('totalSize', 2);
        $nobody = $this->callOperation('GET', "{$path}&instructorId=".$this->unknownId()->value, headers: $as)->assertStatus(200);
        $this->assertSame([null, null, false, null, 0], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('inList'), $nobody->json('place'), $nobody->json('totalSize')], 'An id that names nobody lists nothing.');
        $before = $this->refusalsCounted();
        $this->callOperation('GET', "{$path}&needsTeacher=false", headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame($before + 1, $this->refusalsCounted());
    }

    public function test_the_call_is_refused_with_no_credential_for_an_unknown_program_and_for_a_field_the_list_does_not_take(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $path = '/api/v1/programs/'.$this->made('Kept '.$this->unknownId()->value)->public_id.'/neighbors';

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/programs/'.$this->unknownId()->value.'/neighbors', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $path.'?cursor=abc', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?sort=seats', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    /**
     * A free program of a name, for an audience.
     *
     * @param  string  $name  Its name.
     * @param  ProgramAudience  $audience  Who can come.
     * @param  bool  $offered  Whether it is free to nonmembers too, so a session of it can be made for everyone.
     */
    private function made(string $name, ProgramAudience $audience = ProgramAudience::Everyone, bool $offered = false): Program
    {
        $free = new Money(0, self::CURRENCY);

        return $this->programs->program(new NewProgram($name, '', [new PricingLevelInput(null, null, null, $free, $offered ? $free : null, null, null)], 3600, 5, [], ProgramType::ClassProgram, $audience));
    }

    /**
     * A member in good standing, signed in.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function memberSignedIn(): array
    {
        $membership = $this->fixture->inGoodStanding();

        return $this->signedIn(person: $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail());
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }

    /**
     * The ids of the list of programs, every page of two followed.
     *
     * @param  string  $list  The list's address, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listedIds(string $list, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
