<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Events\EventRegistration;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\PagedListRequest;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Events\AreaDetails;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The areas an event can be held in, as the events part lists them (docs/design.md EVT-25, R410, PRM-3):
 * whoever manages events lists every area not retired, in service or not, by name then id, each with its id
 * and its name alone, and holds an event in one, while every read of access stays refused to them.
 */
final class EventAreasTest extends EventsTestCase
{
    private AreaFixture $areas;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->areas = $this->app->make(AreaFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the paged list's form request after it.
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
        $this->app->forgetInstance(PagedListRequest::class);

        return $response;
    }

    public function test_the_events_role_alone_lists_the_areas_not_retired_by_id_and_name_and_holds_an_event_in_one(): void
    {
        $as = $this->holding(StartingRoles::EVENTS);
        $shop = $this->areas->area('Wood shop');
        $closed = $this->areas->area('Laser room');
        $mark = $this->app->make(Areas::class);
        $this->assertNotInstanceOf(Refusal::class, $mark->takeOutOfService($mark->record($closed->id) ?? throw new \LogicException('No area.'), 'Broken window.', ActedBy::system()));
        $retired = $this->areas->retiredArea('Old room');

        $items = $this->every($as);

        $ids = array_column($items, 'id');
        $this->assertContains($shop->id, $ids);
        $this->assertContains($closed->id, $ids, 'An area out of service is listed like any other.');
        $this->assertNotContains($retired->id, $ids, 'A retired area is offered to no new event.');
        foreach ($items as $item) {
            $this->assertSame(['id', 'etag', 'name'], array_keys($item), 'An area is answered by its id and its name alone.');
        }
        $this->assertSame([['id' => $shop->id, 'name' => $shop->name]], ApiTestCase::withoutTags(array_values(array_filter($items, static fn (array $item): bool => $item['id'] === $shop->id))));

        $category = $this->ground->category();
        $this->callOperationFromRead('POST', '/api/v1/events', [
            'title' => 'Open night',
            'categoryIds' => [$category->id],
            'place' => ['type' => 'area'],
            'meetings' => [['startsAt' => self::iso($this->at(5, 19)), 'endsAt' => self::iso($this->at(5, 21)), 'areas' => [['areaId' => $shop->id]]]],
        ], $this->making($as))->assertStatus(201)->assertJsonPath('place.area.id', $shop->id);
    }

    public function test_the_events_role_alone_is_refused_every_read_and_write_of_access(): void
    {
        $as = $this->holding(StartingRoles::EVENTS);
        $shop = $this->areas->area('Wood shop');

        foreach ([
            ['GET', '/api/v1/areas', null],
            ['GET', "/api/v1/areas/{$shop->id}", null],
            ['GET', '/api/v1/tools', null],
            ['GET', '/api/v1/hardware', null],
            ['POST', '/api/v1/areas', ['name' => 'Area two']],
        ] as [$method, $path, $body]) {
            $this->callOperationFromRead($method, $path, $body, $this->making($as))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }

        $event = $this->events->event('Open night', [$this->ground->category()], EventFixture::area($shop), $this->at(4), ['registration' => EventRegistration::None]);
        $this->callOperationFromRead('PATCH', "/api/v1/events/{$event->public_id}", ['access' => [
            'areaIds' => [$shop->id],
            'tools' => [],
            'startsBeforeSeconds' => 900,
            'endsAfterSeconds' => 900,
            'instructorFirstAtOutsideDoors' => true,
        ]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_the_membership_role_at_view_in_events_is_refused(): void
    {
        $as = $this->holding(StartingRoles::MEMBERSHIP);

        $this->callOperation('GET', '/api/v1/eventAreas', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_list_pages_by_name_then_id_and_refuses_a_cursor_it_did_not_give_and_a_field_it_does_not_declare(): void
    {
        $as = $this->holding(StartingRoles::EVENTS);
        $made = [$this->areas->area('Bay'), $this->areas->area('Bay'), $this->areas->area('Annex')];

        $pages = 0;
        $items = $this->every($as, 2, $pages);

        $this->assertGreaterThanOrEqual(2, $pages);
        $this->assertCount(count($items), array_unique(array_column($items, 'id')), 'No area twice.');
        $where = array_flip(array_column($items, 'id'));
        $bays = [$made[0], $made[1]];
        usort($bays, static fn (AreaDetails $a, AreaDetails $b): int => strcmp($a->name, $b->name));
        $this->assertLessThan($where[$bays[0]->id], $where[$made[2]->id], 'By name.');
        $this->assertLessThan($where[$bays[1]->id], $where[$bays[0]->id], 'By name.');

        $this->callOperation('GET', '/api/v1/eventAreas?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/eventAreas?retired=true', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/eventAreas?limit=201', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_page_reads_the_areas_in_the_same_statements_however_many_there_are(): void
    {
        $as = $this->holding(StartingRoles::EVENTS);
        $this->areas->area('Wood shop');
        $one = $this->statementsOnAreas(fn (): TestResponse => $this->callOperation('GET', '/api/v1/eventAreas', headers: $as)->assertStatus(200));
        for ($i = 0; $i < 5; $i++) {
            $this->areas->area('Bay', $this->areas->area('Building'));
        }
        $many = $this->statementsOnAreas(fn (): TestResponse => $this->callOperation('GET', '/api/v1/eventAreas', headers: $as)->assertStatus(200));

        $this->assertSame($one, $many, 'Eleven areas cost what one does.');
    }

    /**
     * An admin who holds one starting role alone, signed in with a proven session, and the header that
     * names them.
     *
     * @param  string  $role  The starting role's name.
     * @return array<string, string>
     */
    private function holding(string $role): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $found = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($role))->whereNull('retired_at')->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($made['person'], $found, null, ActedBy::system()));

        return $made['headers'];
    }

    /**
     * Every area the list gives, page after page.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $limit  The size of each page.
     * @param  int  $pages  Set to the number of pages read.
     * @return list<array<string, mixed>>
     */
    private function every(array $as, int $limit = 200, int &$pages = 0): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/eventAreas?limit='.$limit.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $pages++;
            /** @var list<array<string, mixed>> $found */
            $found = $page->json('items');
            $this->assertLessThanOrEqual($limit, count($found));
            array_push($items, ...$found);
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * Headers for a call that takes an idempotency key: the caller's, and a fresh key.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    private function making(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'areas-'.$this->unknownId()->value];
    }

    /**
     * How many statements a call ran on the table of areas.
     *
     * @param  \Closure(): TestResponse<Response>  $call  The call.
     */
    private function statementsOnAreas(\Closure $call): int
    {
        $seen = [];
        DB::listen(static function (QueryExecuted $query) use (&$seen): void {
            if (str_contains($query->sql, '"areas"')) {
                $seen[] = $query->sql;
            }
        });
        $call();
        $count = count($seen);

        return $count;
    }
}
