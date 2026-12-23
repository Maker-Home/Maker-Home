<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Database\CountsStatements;

/** Listing the tool sessions, `GET /toolSessions`, with the clock stopped (ACC-9, ACC-13, SEC-59). */
final class ListToolSessionsTest extends ToolSessionsTestCase
{
    use CountsStatements;

    public function test_an_admin_lists_every_session_newest_first_with_what_it_names_and_where_it_stands(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $first = $this->states->inGoodStanding('Sample Member One');
        $second = $this->states->inGoodStanding('Sample Member Two');
        $ended = (string) $this->scan($first, $reader)->json('sessionId');
        $this->travel(12)->minutes();
        $this->scan($first, $reader);
        $this->travel(1)->minutes();
        $open = (string) $this->scan($second, $reader)->json('sessionId');
        $this->travel(3)->minutes();

        $response = $this->list('toolId='.$tool);

        $this->assertRespondsAsDeclared($response);
        $response->assertHeader('Cache-Control', 'no-store');
        $items = $response->json('items');
        $this->assertIsArray($items);
        $this->assertSame([$open, $ended], array_column($items, 'id'));
        $this->assertSame(['Sample Member Two', $tool, $reader['id'], 'onAndOff', true, null, null, false, 180], [$items[0]['person']['name'], $items[0]['tool']['id'], $items[0]['hardware']['id'], $items[0]['mode'], $items[0]['open'], $items[0]['endedAt'], $items[0]['endReason'], $items[0]['endReported'], $items[0]['seconds']]);
        $this->assertSame([false, 'scannedOff', true, 720], [$items[1]['open'], $items[1]['endReason'], $items[1]['endReported'], $items[1]['seconds']]);
    }

    public function test_each_filter_keeps_its_own_sessions(): void
    {
        $tool = $this->tool();
        $other = $this->tool();
        $reader = $this->readerAt($tool);
        $later = $this->readerAt($other);
        $person = $this->states->inGoodStanding();
        $someone = $this->states->inGoodStanding();
        $early = (string) $this->scan($person, $reader)->json('sessionId');
        $this->scan($person, $reader);
        $this->travel(40)->minutes();
        $late = (string) $this->scan($someone, $later)->json('sessionId');
        $moment = now()->utc()->subMinutes(20)->format('Y-m-d\TH:i:s\Z');

        $this->assertSame([$early], $this->ids($this->list('toolId='.$tool)));
        $this->assertSame([$late], $this->ids($this->list('personId='.$someone->public_id)));
        $this->assertSame([$late], $this->ids($this->list('open=true&toolId='.$other)));
        $this->assertSame([], $this->ids($this->list('open=false&toolId='.$other)));
        $this->assertSame([$early], $this->ids($this->list('open=false&personId='.$person->public_id)));
        $this->assertSame([$late], $this->ids($this->list('startedAtFrom='.$moment.'&personId='.$someone->public_id)));
        $this->assertSame([$early], $this->ids($this->list('startedAtBefore='.$moment.'&personId='.$person->public_id)));
        $this->assertSame([], $this->ids($this->list('toolId='.$this->ids->next()->value)), 'A tool that is not there keeps none.');
        $this->assertSame([], $this->ids($this->list('personId='.$this->ids->next()->value)), 'A person who is not there keeps none.');
    }

    public function test_a_steward_lists_their_areas_tools_alone_and_a_tool_beyond_the_limit_keeps_nothing(): void
    {
        $own = $this->area();
        $elsewhere = $this->area();
        $inside = $this->tool(['areaId' => $own]);
        $outside = $this->tool(['areaId' => $elsewhere]);
        $person = $this->states->inGoodStanding();
        $mine = (string) $this->scan($person, $this->readerAt($inside))->json('sessionId');
        $this->scan($this->states->inGoodStanding(), $this->readerAt($outside));
        $steward = $this->steward($own)['headers'];

        $items = $this->list('', $steward)->json('items');
        $this->assertIsArray($items);
        $this->assertSame([$mine], array_column($items, 'id'));
        $this->assertSame($person->public_id, $items[0]['person']['id'], 'The person a session mentions is named to a steward who may not read people.');
        $this->assertSame([], $this->ids($this->list('toolId='.$outside, $steward)->assertStatus(200)), 'A tool beyond the limit keeps nothing, as one that is not there.');
        $this->assertSame([$mine], $this->ids($this->list('toolId='.$inside, $steward)));
        $this->assertSame([$mine], $this->ids($this->list('personId='.$person->public_id, $steward)), 'A filter on a person narrows the sessions the steward reads.');
    }

    public function test_a_page_costs_the_same_statements_for_one_session_as_for_four(): void
    {
        $readers = array_map(fn (int $each): array => $this->readerAt($this->tool()), range(1, 4));
        // Two hours on, so the page started from then holds this test's sessions alone.
        $this->travel(2)->hours();
        $from = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $page = fn (): TestResponse => $this->list('startedAtFrom='.$from)->assertStatus(200);
        $this->scan($this->states->inGoodStanding(), $readers[0]);
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (array_slice($readers, 1) as $reader) {
            $this->scan($this->states->inGoodStanding(), $reader);
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four sessions, each of its own person, tool and reader, cost what one does.');
    }

    public function test_a_page_of_a_persons_activity_reads_four_tool_sessions_in_the_statements_of_one(): void
    {
        $person = $this->states->inGoodStanding();
        foreach (range(1, 4) as $more) {
            $this->scan($person, $this->readerAt($this->tool()));
            $this->travel(1)->minutes();
        }
        $as = $this->admin([...self::everyPermissionOf([Area::Access]), Permission::MembersActivityView, Permission::MembersPersonView])['headers'];
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=toolSession&limit='.$limit, headers: $as)->assertStatus(200)->assertJsonCount($limit, 'items');
        $page(1)();

        $this->assertSame($this->statementCount($page(1)), $this->statementCount($page(4)), 'Four sessions, each at a tool and a reader of its own, cost what one does.');
    }

    public function test_it_asks_the_permission_and_a_recent_reauthentication(): void
    {
        $this->list('', $this->admin(self::everyPermissionOf([Area::Members]))['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'access.toolSession.view');
        $reauthentications = $this->app->make(ReauthenticationVerifier::class);
        $this->assertInstanceOf(ScriptedReauthentications::class, $reauthentications);
        $reauthentications->given = false;

        $this->list('')->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    /**
     * One page of the sessions.
     *
     * @param  string  $query  The query, without its `?`.
     * @param  ?array<string, string>  $as  The caller's headers; the manager's where none are given.
     * @return TestResponse<Response>
     */
    private function list(string $query, ?array $as = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/toolSessions'.($query === '' ? '' : '?'.$query), headers: $as ?? $this->manager['headers']);
    }

    /**
     * The ids of a page's sessions.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @return list<string>
     */
    private function ids(TestResponse $response): array
    {
        $items = $response->assertStatus(200)->json('items');
        $this->assertIsArray($items);

        return array_values(array_map(static fn (array $item): string => (string) $item['id'], $items));
    }

    /**
     * Make an area at the top through the operation.
     *
     * @return string Its id.
     */
    private function area(): string
    {
        return (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(201)->json('id');
    }
}
