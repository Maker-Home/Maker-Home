<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may read a person's history of no-shows, and what it answers (docs/design.md EVT-21, SEC-10): the
 * critical test set. An admin who reads blocks is given every no-show of the person, the newest class
 * first, one that no longer counts among them, each with its step, its excuse and the block it called for,
 * a page at a time and in a fixed number of statements. A caller without the permission is refused, the
 * person themselves too, and a person whose name the caller may not see is refused as one that does not
 * exist.
 */
final class PersonNoShowsTest extends RegistrationBlocksTestCase
{
    public function test_an_admin_who_reads_blocks_is_given_every_no_show_the_newest_class_first(): void
    {
        [$person, $missed, $block] = $this->history();

        $answer = $this->noShows($person, '', $this->reader())->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $items = (array) $answer->json('items');
        $this->assertNull($answer->json('nextCursor'));
        $this->assertSame(
            [$missed[3]->public_id, $missed[2]->public_id, $missed[1]->public_id, $missed[0]->public_id],
            array_map(static fn (array $item): string => (string) $item['registration']['id'], $items),
        );
        $this->assertSame(
            [[true, 1], [false, null], [true, 2], [true, 1]],
            array_map(static fn (array $item): array => [$item['noShow']['counts'], $item['noShow']['step']], $items),
            'The newest ended past the window of the others, so it is a warning again; the excused one counts for nothing.',
        );
        $this->assertSame($this->classOf($missed[3])->public_id, $items[0]['registration']['event']['id']);
        $this->assertNotNull($items[0]['registration']['endsOn']);
        $this->assertNull($items[0]['noShowExcuse']);
        $this->assertSame('Was in hospital that week.', $items[1]['noShowExcuse']['reason']);
        $this->assertNotNull($items[1]['noShow']['excusedAt']);
        $this->assertSame(
            [null, null, 'active', null],
            array_map(static fn (array $item): ?string => $item['block']['status'] ?? null, $items),
            'The excused one ended more than the window before now, so it never got a block of its own.',
        );
        $this->assertSame($block, $items[2]['block']['id']);
    }

    public function test_a_second_page_goes_on_where_the_first_ended(): void
    {
        [$person, $missed] = $this->history();
        $reader = $this->reader();

        $first = $this->noShows($person, 'limit=3', $reader)->assertStatus(200);
        $cursor = (string) $first->json('nextCursor');
        $this->assertNotSame('', $cursor);
        $second = $this->noShows($person, 'limit=3&cursor='.$cursor, $reader)->assertStatus(200);

        $this->assertSame(
            [[$missed[3]->public_id, $missed[2]->public_id, $missed[1]->public_id], [$missed[0]->public_id], null],
            [array_column(array_column((array) $first->json('items'), 'registration'), 'id'), array_column(array_column((array) $second->json('items'), 'registration'), 'id'), $second->json('nextCursor')],
        );
    }

    public function test_a_caller_without_the_permission_is_refused_and_the_person_too(): void
    {
        [$person] = $this->history();
        [, $member] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $this->member(null));
        [, $themselves] = $this->signedIn(person: $person);

        $this->noShows($person, '', $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.registrationBlock.view');
        $own = $this->noShows($person, '', $themselves)->assertStatus(403)->assertJsonPath('error.permission', 'events.registrationBlock.view');
        $this->assertArrayNotHasKey('items', (array) $own->json());
    }

    public function test_a_person_whose_name_the_caller_may_not_see_is_refused_as_one_that_does_not_exist(): void
    {
        [$person] = $this->history();
        [, $blind] = $this->signedIn([Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView]);

        $hidden = $this->noShows($person, '', $blind)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/noShows', headers: $blind)->assertStatus(403);
        $this->assertSame(array_diff_key((array) $nobody->json('error'), ['requestId' => true]), array_diff_key((array) $hidden->json('error'), ['requestId' => true]));
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/noShows', headers: $this->reader())->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_number_of_statements_does_not_grow_with_the_rows(): void
    {
        [$person] = $this->history();
        $reader = $this->reader();
        $this->noShows($person, 'limit=2', $reader)->assertStatus(200);

        $two = $this->statementsOf(fn (): mixed => $this->noShows($person, 'limit=2', $reader)->assertStatus(200)->assertJsonCount(2, 'items'));
        $four = $this->statementsOf(fn (): mixed => $this->noShows($person, 'limit=4', $reader)->assertStatus(200)->assertJsonCount(4, 'items'));

        $this->assertSame($two, $four);
    }

    /**
     * A person who missed four classes: the first a warning, the second calling for a block that an admin
     * approved, the third excused, which withdraws the block it then called for, and the fourth more than
     * the window's days after the others.
     *
     * @return array{0: Person, 1: list<Registration>, 2: string} The person, their no-shows the oldest class first, and the block's id.
     */
    private function history(): array
    {
        $person = $this->member();
        $classes = [$this->aClass(3), $this->aClass(10), $this->aClass(17), $this->aClass(400)];
        $missed = [];
        foreach ($classes as $class) {
            $missed[] = $this->registered($class, $person);
        }
        foreach ($classes as $class) {
            $this->submit($class);
        }
        $decider = $this->decider();
        $block = (string) $this->callOperation('GET', '/api/v1/registrationBlocks?personId='.$person->public_id, headers: $decider)->json('items.0.id');
        $this->approve($block, $decider)->assertStatus(200);
        $this->excuseThrough($missed[2], $decider)->assertStatus(200);

        return [$person, $missed, $block];
    }

    /**
     * List a person's no-shows.
     *
     * @param  Person  $person  The person.
     * @param  string  $query  The query, without its question mark.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function noShows(Person $person, string $query, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/noShows'.($query === '' ? '' : '?'.$query), headers: $as);
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}
