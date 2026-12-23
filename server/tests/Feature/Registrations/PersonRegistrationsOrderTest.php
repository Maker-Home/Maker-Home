<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RegistrationSort;
use App\Http\Requests\Registrations\ListPersonRegistrationsRequest;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationResources;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Registrations\RegistrationFilter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The order of a person's registrations and when each one's session starts: the newest first without a sort or with
 * `-createdAt` and the oldest first with `createdAt`, in pages that neither repeat nor skip one, each registration
 * answering when its session starts, in the same statements whatever the limit (ADM-2, POR-8, API-5).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class PersonRegistrationsOrderTest extends AttendanceTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonRegistrationsRequest::class);

        return $response;
    }

    public function test_the_newest_come_first_without_a_sort_and_with_minus_created_at_and_the_oldest_first_with_created_at_in_two_pages_each(): void
    {
        $person = $this->member(null);
        [$first, $second, $third] = $this->threeRegistrations($person);
        $as = $this->reader($person);
        $path = $this->listOf($person);

        $this->assertSame([$third->public_id, $second->public_id, $first->public_id], $this->walk($path.'?sort=-createdAt&limit=2', $as));
        $this->assertSame([$third->public_id, $second->public_id, $first->public_id], $this->walk($path.'?limit=2', $as));
        $this->assertSame([$first->public_id, $second->public_id, $third->public_id], $this->walk($path.'?sort=createdAt&limit=2', $as));
    }

    public function test_two_registrations_made_at_one_moment_come_by_their_row_across_a_pages_edge_under_each_sort(): void
    {
        $person = $this->member(null);
        // The clock stands still, so the first two are made at one moment.
        $first = $this->registered($this->aClass(3), $person);
        $second = $this->registered($this->aClass(4), $person);
        $this->travel(1)->minutes();
        $third = $this->registered($this->aClass(5), $person);
        $this->assertTrue($first->created_at->equalTo($second->created_at));
        $as = $this->reader($person);
        $path = $this->listOf($person);

        $this->assertSame([$first->public_id, $second->public_id, $third->public_id], $this->walk($path.'?sort=createdAt&limit=1', $as, 3));
        $this->assertSame([$third->public_id, $second->public_id, $first->public_id], $this->walk($path.'?sort=-createdAt&limit=1', $as, 3));
        $this->assertSame([$third->public_id, $second->public_id, $first->public_id], $this->walk($path.'?limit=1', $as, 3));
    }

    public function test_a_cursor_given_under_one_sort_is_refused_under_the_other(): void
    {
        $person = $this->member(null);
        $this->threeRegistrations($person);
        $as = $this->reader($person);
        $path = $this->listOf($person);
        $newest = (string) $this->callOperation('GET', $path.'?sort=-createdAt&limit=1', headers: $as)->assertStatus(200)->json('nextCursor');
        $oldest = (string) $this->callOperation('GET', $path.'?sort=createdAt&limit=1', headers: $as)->assertStatus(200)->json('nextCursor');

        $this->callOperation('GET', $path.'?sort=createdAt&limit=1&cursor='.urlencode($newest), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode($oldest), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode($newest), headers: $as)->assertStatus(200);
    }

    #[Group('slow')]
    public function test_the_attendance_filter_keeps_the_newest_first_under_minus_created_at(): void
    {
        $person = $this->member(null);
        [$first, , $third] = $this->threeRegistrations($person);
        foreach ([$first, $third] as $registration) {
            $session = $this->stored(Session::class)->whereKey($registration->session_id)->sole();
            $this->travelTo($session->starts_at);
            $this->checkIn($session, $registration, $this->attendanceTaker())->assertStatus(201);
        }

        $kept = $this->callOperation('GET', $this->listOf($person).'?attendance=attended&sort=-createdAt', headers: $this->reader($person))->assertStatus(200);

        $this->assertSame([$third->public_id, $first->public_id], array_column((array) $kept->json('items'), 'id'));
    }

    public function test_each_registration_answers_when_its_event_starts(): void
    {
        $person = $this->member(null);
        [$first] = $this->threeRegistrations($person);
        $starts = $this->stored(Session::class)->whereKey($first->session_id)->sole()->starts_at;

        $items = array_column((array) $this->callOperation('GET', $this->listOf($person), headers: $this->reader($person))->assertStatus(200)->json('items'), null, 'id');

        $this->assertTrue(CarbonImmutable::parse((string) $items[$first->public_id]['sessionStartsAt'])->equalTo($starts));
    }

    public function test_a_page_is_read_in_the_same_statements_whatever_its_limit(): void
    {
        $person = $this->member(null);
        $this->threeRegistrations($person);
        $read = fn (int $limit): \Closure => function () use ($person, $limit): void {
            $page = $this->app->make(RegistrationReader::class)->page(new RegistrationFilter(personKey: $person->id, sort: RegistrationSort::CreatedAtDescending), new PageRequest(null, $limit));
            $this->assertInstanceOf(Page::class, $page);
            $this->assertCount($limit, $this->app->make(RegistrationResources::class)->registrations($page->items));
        };

        $this->assertSame($this->statementsOf($read(1)), $this->statementsOf($read(3)));
    }

    public function test_a_page_of_four_registrations_read_by_their_person_costs_the_statements_of_one(): void
    {
        $person = $this->member(null);
        $as = $this->reader($person);
        $page = function () use ($person, $as): void {
            $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $as)->assertStatus(200);
        };
        $count = fn (): int => count((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $as)->json('items'));
        $this->registered($this->aClass(3), $person);
        $this->assertSame(1, $count());
        $one = $this->statementsOf($page);
        foreach ([4, 5, 6] as $days) {
            $this->registered($this->aClass($days), $person);
        }

        $this->assertSame(4, $count());
        $this->assertSame($one, $this->statementsOf($page), 'Four registrations, each for a class and a program of its own, cost what one does.');
    }

    /**
     * Three registrations of a person for three classes, a minute apart, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<Registration>
     */
    private function threeRegistrations(Person $person): array
    {
        $made = [];
        foreach ([3, 4, 5] as $days) {
            $made[] = $this->registered($this->aClass($days), $person);
            $this->travel(1)->minutes();
        }

        return $made;
    }

    /**
     * The headers of the person, who reads their own registrations, signed in now.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function reader(Person $person): array
    {
        return $this->signedIn(person: $person)[1];
    }

    /**
     * The headers of an admin who takes attendance, signed in now.
     *
     * @return array<string, string>
     */
    private function attendanceTaker(): array
    {
        return $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null))[1];
    }

    /**
     * The path of a person's registrations.
     *
     * @param  Person  $person  The person.
     */
    private function listOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/registrations';
    }

    /**
     * Every registration a list gives, page after page.
     *
     * @param  string  $path  The list's first page, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $expectedPages  How many pages it must take.
     * @return list<string> The registrations' ids, in the order given.
     */
    private function walk(string $path, array $as, int $expectedPages = 2): array
    {
        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->callOperation('GET', $path.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 5);
        $this->assertSame($expectedPages, $pages, 'Each page is as full as its limit.');

        return array_map(strval(...), $ids);
    }

    /**
     * How many statements a read makes, after the same read once before.
     *
     * @param  \Closure(): void  $read  The read.
     */
    private function statementsOf(\Closure $read): int
    {
        $read();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
