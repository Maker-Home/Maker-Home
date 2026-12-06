<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\RecordingRefusedPermissions;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * readAnnouncementNeighbors (docs/design.md ADM-1, MSG-12): an announcement's place in the list of announcements,
 * the newest start first, as listing them gives the caller it. The announcements on either side are those beside
 * it on the caller's own list, under its status filter, with its place and the list's total, each named by its
 * title, and one the filter does not keep holds its place outside the list. Each caller steps through what its
 * list gives it: a reader of every broadcast every one, anyone signed in the current ones, a visitor the current
 * ones shown to everyone. An announcement the caller may not read is refused as reading it refuses it, the
 * scheduled or the ended ones alone as the list refuses them, each counted the same; and the call takes no field
 * of a page.
 */
final class ReadAnnouncementNeighborsTest extends AnnouncementsTestCase
{
    private RecordingRefusedPermissions $refused;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->refused = new RecordingRefusedPermissions;
        $this->app->instance(RefusedPermissions::class, $this->refused);
    }

    public function test_the_announcements_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_its_filter(): void
    {
        $made = $this->fourAnnouncements();
        [, $reader] = $this->signedIn([Permission::MessagesBroadcastView]);

        $this->assertStepsAsListed($reader, '', array_values(array_diff_key($made, ['endedByRetire' => true])), 'a reader');
        $this->assertStepsAsListed($reader, '&retired=true', [$made['endedByRetire']], 'a reader of the retired ones');
        $this->assertStepsAsListed($reader, '&status=current', [$made['currentEveryone'], $made['currentSignedIn']], 'a reader of the current ones');

        $kept = $this->neighborsOf($made['scheduled'], $reader, '?status=current')->assertStatus(200);
        $this->assertSame([false, null], [$kept->json('inList'), $kept->json('place')], 'One the filter does not keep is not in the list.');
        $this->assertSame($made['currentSignedIn'], $kept->json('next.id'), 'It holds its place by its start: the newest current one comes after it.');
        $middle = $this->neighborsOf($made['currentSignedIn'], $reader, '?status=current')->assertStatus(200);
        $this->assertSame($this->announcement($made['currentEveryone'])->title, $middle->json('next.name'), 'A neighbor is named by its title, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
    }

    public function test_each_caller_steps_through_what_its_list_gives_it_and_is_refused_as_the_read_and_the_list_refuse_it(): void
    {
        $made = $this->fourAnnouncements();
        [$readerPerson] = $this->signedIn([Permission::MessagesBroadcastView]);
        [, $member] = $this->signedIn();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListView]));
        // Each caller: the announcements its list gives, and those it gives alone where the retired ones are asked.
        $callers = [
            'a visitor' => [[], ['currentEveryone'], []],
            'a member' => [$member, ['currentEveryone', 'currentSignedIn'], []],
            'an integration key' => [$key, ['currentEveryone', 'currentSignedIn'], []],
            'a reader\'s personal token' => [$this->signedInWithPersonalToken([], $readerPerson)[1], array_keys(array_diff_key($made, ['endedByRetire' => true])), ['endedByRetire']],
        ];
        foreach ($callers as $who => [$headers, $readable, $retired]) {
            $this->assertStepsAsListed($headers, '', array_map(static fn (string $name): string => $made[$name], $readable), $who);
            if ($retired !== []) {
                $this->assertStepsAsListed($headers, '&retired=true', array_map(static fn (string $name): string => $made[$name], $retired), $who.' asking the retired ones');
            }
            foreach (array_diff(array_keys($made), $readable, $retired) as $name) {
                $counted = count($this->refused->counted);
                $read = $this->callOperation('GET', '/api/v1/announcements/'.$made[$name], headers: $headers)->assertStatus(403);
                $countedByRead = count($this->refused->counted) - $counted;
                $placed = $this->neighborsOf($made[$name], $headers)->assertStatus(403);
                $this->assertSame($read->json('error'), $placed->json('error'), "{$who}: {$name} is refused as reading it is.");
                $this->assertSame($countedByRead, count($this->refused->counted) - $counted - $countedByRead, "{$who}: counted as the read counts it.");
            }
        }

        foreach (['scheduled', 'ended'] as $status) {
            $counted = count($this->refused->counted);
            $listed = $this->callOperation('GET', '/api/v1/announcements?status='.$status, headers: $member)->assertStatus(403);
            $countedByList = count($this->refused->counted) - $counted;
            $placed = $this->neighborsOf($made['currentSignedIn'], $member, '?status='.$status)->assertStatus(403);
            $this->assertSame($listed->json('error'), $placed->json('error'), "The {$status} ones alone are refused as the list refuses them.");
            $this->assertSame(1, $countedByList);
            $this->assertSame($countedByList, count($this->refused->counted) - $counted - $countedByList, 'Counted as the list counts it.');
        }
    }

    public function test_an_unknown_announcement_is_not_found_and_the_read_takes_no_field_of_a_page(): void
    {
        $made = $this->fourAnnouncements();
        [, $reader] = $this->signedIn([Permission::MessagesBroadcastView]);

        $unknown = $this->unknownId()->value;
        foreach ([[], $reader] as $headers) {
            $this->assertSame($this->callOperation('GET', '/api/v1/announcements/'.$unknown, headers: $headers)->assertStatus(404)->json('error'), $this->neighborsOf($unknown, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound')->json('error'), 'An unknown id is answered as reading it answers it.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->neighborsOf($made['currentEveryone'], $reader, "?{$field}={$value}")->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Four announcements posted through the operation, the oldest start first: current and shown to everyone;
     * current and shown to those signed in; ended by being retired; scheduled to start in two days and shown to
     * everyone. Their ids by those names.
     *
     * @return array<string, string>
     */
    private function fourAnnouncements(): array
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = [
            'currentEveryone' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201)->json('id'),
            'currentSignedIn' => (string) $this->announce($admin, ['websiteVisibility' => 'signedIn'])->assertStatus(201)->json('id'),
            'endedByRetire' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201)->json('id'),
            'scheduled' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone', 'startsAt' => $this->moment($this->now()->addDays(2))])->assertStatus(201)->json('id'),
        ];
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$made['endedByRetire'], headers: $admin)->assertStatus(200);

        return $made;
    }

    /**
     * Read the caller's whole list under a filter, and hold each announcement given to its place: the rows on
     * either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @param  string  $filter  The list's filter, begun with `&`; empty for none.
     * @param  list<string>  $announcements  The announcements' ids.
     * @param  string  $case  The case, for a failure.
     */
    private function assertStepsAsListed(array $headers, string $filter, array $announcements, string $case): void
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/announcements?limit=200&returnTotalSize=true'.$filter.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $walked = [...$walked, ...array_map(strval(...), array_column((array) $page->json('items'), 'id'))];
            $total = (int) $page->json('totalSize');
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $query = $filter === '' ? '' : '?'.substr($filter, 1);
        foreach ($announcements as $announcement) {
            $place = array_search($announcement, $walked, true);
            $this->assertIsInt($place, "{$case}: {$announcement} is listed.");
            $placed = $this->neighborsOf($announcement, $headers, $query)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$announcement}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$announcement}.");
            $this->assertSame([$place + 1, $total, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')], "{$case}: the place of {$announcement}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }
    }

    /**
     * An announcement's place.
     *
     * @param  string  $announcementId  The announcement's id.
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @param  string  $query  The query, begun with `?`; empty for none.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $announcementId, array $headers, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/announcements/'.$announcementId.'/neighbors'.$query, headers: $headers);
    }
}
