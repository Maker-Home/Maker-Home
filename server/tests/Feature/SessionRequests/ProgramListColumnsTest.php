<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\ProgramDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The list of programs as its admins read it (docs/design.md ADM-1, EVT-17, EVT-20, CERT-11): each program's
 * last session, the started session that started last, a class's and an event's alike, passing over one canceled, private, not published or
 * yet to come; how many instructors it has, counting only those the caller may be shown by name and left
 * out without the permission; the four orders, a program never offered standing as the oldest, across
 * pages; and a page of one program read in the statements of a page of many.
 */
final class ProgramListColumnsTest extends SessionRequestsTestCase
{
    public function test_the_last_session_passes_over_a_canceled_private_unpublished_or_coming_class(): void
    {
        $program = $this->program();
        $this->classOf($program, 1);
        $last = $this->classOf($program, 4);
        $this->classOf($program, 5, publish: false);
        $this->classOf($program, 5, publish: false, private: true);
        $canceled = $this->classOf($program, 5);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The instructor is ill.'));
        $this->classOf($program, 9);
        $coming = $this->program();
        $this->classOf($coming, 9);
        $started = self::iso($this->at(4));
        $this->travel(6)->days();
        [, $as] = $this->signedIn();

        $read = $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $as)->assertStatus(200);
        $this->assertSame([$last->public_id, $program->name, $started], [$read->json('lastSession.id'), $read->json('lastSession.title'), $read->json('lastSession.startsAt')]);
        $listed = $this->pageOf($as, 'search='.urlencode($program->name));
        $this->assertSame($last->public_id, $listed[$program->id]['lastSession']['id'] ?? null);
        $this->callOperation('GET', '/api/v1/programs/'.$coming->id, headers: $as)->assertStatus(200)->assertJsonPath('lastSession', null);
    }

    public function test_an_event_gives_its_last_and_next_session_as_a_class_does(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $word = $this->unknownId()->value;
        $class = $this->named('Lathe '.$word, $admin);
        $free = ['amount' => 0, 'currency' => $this->money(0)->currency];
        $event = (string) $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'Game night '.$word, 'agreementsAsked' => false, 'pricingLevels' => [['memberPrice' => $free, 'nonmemberPrice' => $free]]], [...$admin, 'Idempotency-Key' => 'program-'.self::idempotencyKey()])
            ->assertStatus(201)->json('id');
        $sessions = [];
        foreach (['class' => $class->id, 'event' => $event] as $type => $id) {
            $sessions[$type] = [
                $this->sessions->event('Class', [$this->category], self::elsewhere(), $this->at(1), ['programId' => $id])->public_id,
                $this->sessions->event('Class', [$this->category], self::elsewhere(), $this->at(9), ['programId' => $id])->public_id,
            ];
        }
        $this->travel(5)->days();
        [, $as] = $this->signedIn();

        foreach (['class' => $class->id, 'event' => $event] as $type => $id) {
            $read = $this->callOperation('GET', '/api/v1/programs/'.$id, headers: $as)->assertStatus(200);
            $this->assertSame($sessions[$type], [$read->json('lastSession.id'), $read->json('nextSession.id')], 'The '.$type.' gives its last and next session.');
            $listed = $this->pageOf($as, 'search='.$word);
            $this->assertSame($sessions[$type], [$listed[$id]['lastSession']['id'] ?? null, $listed[$id]['nextSession']['id'] ?? null], 'The list gives the '.$type.'\'s too.');
        }
        $this->assertEqualsCanonicalizing([$class->id, $event], array_keys($this->pageOf($as, 'scheduled=true&search='.$word)), 'Both have a session coming.');
    }

    public function test_the_instructor_count_counts_every_instructor_and_is_left_out_without_the_permission(): void
    {
        $program = $this->program();
        $none = $this->program();
        $instructors = $this->app->make(ProgramInstructors::class);
        $this->assertTrue($instructors->add(null, $this->model($program), $this->people->person(name: 'Avery Example')));
        $this->assertTrue($instructors->add(null, $this->model($program), $this->people->person(name: 'Blake Example')));
        [, $naming] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);
        [, $reader] = $this->signedIn([Permission::EventsProgramView]);

        $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $naming)->assertStatus(200)->assertJsonPath('instructorCount', 2);
        $this->callOperation('GET', '/api/v1/programs/'.$none->id, headers: $naming)->assertStatus(200)->assertJsonPath('instructorCount', 0);
        $this->assertSame(2, $this->pageOf($naming, 'search='.urlencode($program->name))[$program->id]['instructorCount'] ?? null);
        $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $blind)->assertStatus(200)->assertJsonPath('instructorCount', 2);
        $this->assertArrayNotHasKey('instructorCount', (array) $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $reader)->assertStatus(200)->json());
    }

    public function test_each_order_runs_across_pages_with_a_program_never_offered_as_the_oldest(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramEdit]);
        // The four share a word of their own, and the list is searched by it, so other tests' programs never come between them.
        $word = $this->unknownId()->value;
        $never = $this->named('Drawing '.$word, $admin);
        $older = $this->named('Brazing '.$word, $admin);
        $newer = $this->named('Casting '.$word, $admin);
        $alsoNever = $this->named('Anodizing '.$word, $admin);
        $this->classOf($older, 1);
        $this->classOf($newer, 3);
        $this->classOf($newer, 10);
        [$first, $second] = $this->model($never)->id < $this->model($alsoNever)->id ? [$never, $alsoNever] : [$alsoNever, $never];
        $this->travel(5)->days();
        [, $as] = $this->signedIn();

        $this->assertSame([$alsoNever->id, $older->id, $newer->id, $never->id], $this->idsInOrder($as, $word, null));
        $this->assertSame([$alsoNever->id, $older->id, $newer->id, $never->id], $this->idsInOrder($as, $word, 'name'));
        $this->assertSame([$never->id, $newer->id, $older->id, $alsoNever->id], $this->idsInOrder($as, $word, '-name'));
        $this->assertSame([$first->id, $second->id, $older->id, $newer->id], $this->idsInOrder($as, $word, 'lastSession'));
        $this->assertSame([$newer->id, $older->id, $second->id, $first->id], $this->idsInOrder($as, $word, '-lastSession'));
        $this->callOperation('GET', '/api/v1/programs?sort=nextSession', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_page_of_one_program_is_read_in_the_statements_of_a_page_of_many(): void
    {
        [, $editor] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramEdit]);
        $word = $this->unknownId()->value;
        $instructors = $this->app->make(ProgramInstructors::class);
        for ($made = 0; $made < 6; $made++) {
            $program = $this->named(sprintf('Program %02d %s', $made, $word), $editor);
            $this->classOf($program, 1 + $made);
            $this->assertTrue($instructors->add(null, $this->model($program), $this->people->withSignIn()));
        }
        $this->travel(8)->days();
        [, $admin] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::MembersPersonView]);

        // A first call stamps the role it uses (PRM-8); the calls counted come after it.
        $this->callOperation('GET', '/api/v1/programs?limit=1&search='.$word, headers: $admin)->assertStatus(200);
        foreach (['name', 'lastSession'] as $sort) {
            $one = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/programs?limit=1&sort='.$sort.'&search='.$word, headers: $admin)->assertStatus(200));
            $many = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/programs?limit=6&sort='.$sort.'&search='.$word, headers: $admin)->assertStatus(200));
            $this->assertSame($one, $many, 'Ordered by '.$sort.', one program and six cost the same statements.');
        }
        $page = (array) $this->callOperation('GET', '/api/v1/programs?limit=6&search='.$word, headers: $admin)->json('items');
        $this->assertCount(6, array_filter($page, static fn (mixed $item): bool => is_array($item) && $item['lastSession'] !== null && is_int($item['instructorCount']) && $item['instructorCount'] > 0));
    }

    /**
     * A program for everyone, given a name.
     *
     * @param  string  $name  Its name.
     * @param  array<string, string>  $admin  Who renames it.
     */
    private function named(string $name, array $admin): ProgramDetails
    {
        $program = $this->program();
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['name' => $name], $admin)->assertStatus(200);

        return $program;
    }

    /**
     * A program as stored.
     *
     * @param  ProgramDetails  $program  The program.
     */
    private function model(ProgramDetails $program): Program
    {
        $model = $this->stored(Program::class)->where('public_id', $program->id)->sole();
        $this->assertInstanceOf(Program::class, $model);

        return $model;
    }

    /**
     * The ids the list gives a caller for a search, in an order, two to a page, every page read; and every
     * page read again going back from the last by each page's `previousCursor`, which must be the pages
     * that went forward, the first of them with no `previousCursor`.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $word  The search.
     * @param  ?string  $sort  The order; null for none sent.
     * @return list<string>
     */
    private function idsInOrder(array $as, string $word, ?string $sort): array
    {
        $read = function (?string $cursor) use ($as, $word, $sort): TestResponse {
            return $this->callOperation('GET', '/api/v1/programs?limit=2&search='.$word.($sort === null ? '' : '&sort='.$sort).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
        };
        $ids = static fn (TestResponse $response): array => array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['id'] ?? '') : '', (array) $response->json('items'));
        $pages = [];
        $cursor = null;
        $previous = null;
        do {
            $response = $read($cursor);
            $pages[] = $ids($response);
            $previous = $response->json('previousCursor');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $back = [];
        while (is_string($previous)) {
            $response = $read($previous);
            $back[] = $ids($response);
            $previous = $response->json('previousCursor');
        }
        $this->assertSame(array_reverse(array_slice($pages, 0, -1)), $back, 'Ordered by '.($sort ?? 'default').', the pages going back are the pages that went forward.');

        return array_values(array_merge(...$pages));
    }

    /**
     * The programs of one page the list gives a caller, by their ids.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $query  The query.
     * @return array<string, array<string, mixed>>
     */
    private function pageOf(array $as, string $query): array
    {
        $items = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/programs?limit=200&'.$query, headers: $as)->assertStatus(200)->json('items') as $item) {
            /** @var array<string, mixed> $item */
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return count($log);
    }
}
