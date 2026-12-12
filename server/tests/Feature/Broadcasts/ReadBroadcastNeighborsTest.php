<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\GrantLimit;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * readBroadcastNeighbors (docs/design.md ADM-1, MSG-4): a broadcast's place in the list of broadcasts, the
 * newest first, as listing the broadcasts gives it. The broadcasts on either side are those beside it on the
 * list's own pages, under the list's status filter, with its place and the list's total, each named by its
 * name, and one the filter does not keep holds its place outside the list. Every caller the list answers steps
 * through it; every caller the list refuses is refused here in the same words and counted the same, a role
 * held under a limit to a mailing list among them, since viewing broadcasts is never held under a limit; and the
 * call takes no field of a page.
 */
final class ReadBroadcastNeighborsTest extends BroadcastsTestCase
{
    public function test_the_broadcasts_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_its_filter(): void
    {
        $list = $this->lists->subscribed();
        $older = $this->broadcasts->draft([$list])->public_id;
        $scheduled = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->addDay()->toImmutable())->public_id;
        $newer = $this->broadcasts->draft([$list])->public_id;
        [, $viewer] = $this->signedIn([Permission::MessagesBroadcastView]);

        $walked = $this->assertStepsAsListed($viewer, '', [$older, $scheduled, $newer]);
        $this->assertSame([$newer, $scheduled, $older], array_slice($walked, 0, 3), 'The newest first.');
        $this->assertStepsAsListed($viewer, '&status=draft', [$older, $newer]);

        $kept = $this->neighborsOf($scheduled, $viewer, '?status=draft')->assertStatus(200);
        $this->assertSame([$newer, $older, false, null], [$kept->json('previous.id'), $kept->json('next.id'), $kept->json('inList'), $kept->json('place')], 'One the filter does not keep holds its place outside the list.');
        $middle = $this->neighborsOf($scheduled, $viewer)->assertStatus(200);
        $this->assertSame([$this->nameOf($newer), $this->nameOf($older)], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
    }

    public function test_every_caller_the_list_answers_steps_and_every_caller_it_refuses_is_refused_in_its_words_and_counted_the_same(): void
    {
        $mine = $this->lists->subscribed();
        $within = $this->broadcasts->draft([$mine])->public_id;
        $twoLists = $this->broadcasts->draft([$mine, $this->lists->subscribed()])->public_id;
        [$viewer, $asViewer] = $this->signedIn([Permission::MessagesBroadcastView]);
        $answered = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesBroadcastView])),
        ];
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed($headers, '', [$within, $twoLists], $who);
        }

        [$limited, $asLimited] = $this->signedIn();
        $this->grantPermissions($limited, [Permission::MessagesBroadcastView, Permission::MessagesBroadcastSend], new GrantLimit(HoldingLimitType::MailingList, $mine->public_id));
        $refused = [
            'no credential' => [[], 401, $within],
            'a person without the permission' => [$this->signedIn()[1], 403, $within],
            'a personal token whose person lacks it' => [$this->signedInWithPersonalToken()[1], 403, $within],
            'an integration key without it' => [KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListView])), 403, $within],
            'a role held under a limit to a list, of a broadcast to that list' => [$asLimited, 403, $within],
        ];
        foreach ($refused as $who => [$headers, $status, $broadcast]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/broadcasts', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($broadcast, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
    }

    public function test_an_unknown_broadcast_is_not_found_and_the_read_takes_no_field_of_a_page(): void
    {
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()])->public_id;
        [, $as] = $this->signedIn([Permission::MessagesBroadcastView]);

        $this->neighborsOf($this->unknownId()->value, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->neighborsOf($broadcast, $as, "?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Read the caller's whole list under a filter, and hold each broadcast given to its place: the rows on
     * either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $filter  The list's filter, begun with `&`; empty for none.
     * @param  list<string>  $broadcasts  The broadcasts' ids.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the list gave, in order.
     */
    private function assertStepsAsListed(array $headers, string $filter, array $broadcasts, string $case = 'a viewer'): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/broadcasts?limit=200'.$filter.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $walked = [...$walked, ...array_map(strval(...), array_column((array) $page->json('items'), 'id'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $total = (int) $this->callOperation('GET', '/api/v1/broadcasts?limit=1&returnTotalSize=true'.$filter, headers: $headers)->assertStatus(200)->json('totalSize');
        $query = $filter === '' ? '' : '?'.substr($filter, 1);
        foreach ($broadcasts as $broadcast) {
            $place = array_search($broadcast, $walked, true);
            $this->assertIsInt($place, "{$case}: {$broadcast} is listed.");
            $placed = $this->neighborsOf($broadcast, $headers, $query)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$broadcast}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$broadcast}.");
            $this->assertSame([$place + 1, $total, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')], "{$case}: the place of {$broadcast}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A broadcast's place.
     *
     * @param  string  $broadcastId  The broadcast's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  string  $query  The query, begun with `?`; empty for none.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $broadcastId, array $headers, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcastId.'/neighbors'.$query, headers: $headers);
    }

    /**
     * A broadcast's name, as it is on record.
     *
     * @param  string  $broadcastId  The broadcast's id.
     */
    private function nameOf(string $broadcastId): string
    {
        return (string) DB::table('broadcasts')->where('public_id', $broadcastId)->value('name');
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
