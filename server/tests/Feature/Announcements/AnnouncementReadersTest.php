<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\Permission;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Services\Announcements\AnnouncementRepository;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Refusal;
use Tests\Support\Api\RecordingRefusedPermissions;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who reads which announcement (docs/design.md MSG-12, SEC-10, SEC-28): a visitor a current one shown to
 * everyone; anyone signed in, a person or an integration key, every current one; a reader of every broadcast
 * every one, scheduled and ended among them. Any other is refused by the read and left off the list, the
 * scheduled or the ended ones alone are refused as a missing permission and counted as one, the If-Match
 * answer of a change agrees with the read, and the list is ordered by start, each filter agreeing with the
 * status the read gives.
 */
final class AnnouncementReadersTest extends AnnouncementsTestCase
{
    private RecordingRefusedPermissions $refused;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->refused = new RecordingRefusedPermissions;
        $this->swap(RefusedPermissions::class, $this->refused);
    }

    public function test_each_caller_reads_and_lists_only_what_it_may_and_is_told_nothing_of_the_rest(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = $this->fiveAnnouncements($admin);
        [, $member] = $this->signedIn();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListView]));
        [, $token] = $this->signedInWithPersonalToken();
        [$readerPerson, $reader] = $this->signedIn([Permission::MessagesBroadcastView]);
        // The reader's own personal token, which does whatever the reader may.
        [, $readerToken] = $this->signedInWithPersonalToken([], $readerPerson);
        $reads = [
            'visitor' => [[], ['currentEveryone']],
            'member' => [$member, ['currentEveryone', 'currentSignedIn']],
            'key' => [$key, ['currentEveryone', 'currentSignedIn']],
            'personal token' => [$token, ['currentEveryone', 'currentSignedIn']],
            'reader' => [$reader, array_keys($made)],
            'reader\'s personal token' => [$readerToken, array_keys($made)],
        ];

        foreach ($reads as $who => [$headers, $readable]) {
            foreach ($made as $name => $id) {
                $read = $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $headers);
                if (in_array($name, $readable, true)) {
                    $this->assertSame(200, $read->status(), "{$who} reads {$name}");
                } else {
                    $read->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
                }
            }
            $this->assertSame($this->ordered($made, array_values(array_diff($readable, ['endedByRetire']))), $this->listed($headers, '', $made), "The list {$who} is given, the retired left out.");
        }
        $this->assertSame([$made['endedByRetire']], $this->listed($reader, '&retired=true', $made), 'The retired ones alone where a reader asks.');
        $this->callOperation('GET', '/api/v1/announcements?retired=true', headers: $member)->assertStatus(403)->assertJsonPath('error.permission', 'messages.broadcast.view');
    }

    public function test_the_scheduled_or_the_ended_ones_alone_are_refused_to_anyone_but_a_broadcast_reader_and_counted(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = $this->fiveAnnouncements($admin);
        [, $member] = $this->signedIn();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesMailingListView]));
        [, $reader] = $this->signedIn([Permission::MessagesBroadcastView]);

        foreach (['scheduled', 'ended'] as $status) {
            foreach ([[], $member, $key, $this->signedInWithPersonalToken()[1]] as $headers) {
                $counted = count($this->refused->counted);
                $this->callOperation('GET', '/api/v1/announcements?status='.$status, headers: $headers)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.broadcast.view');
                $this->assertCount($counted + 1, $this->refused->counted, 'The refusal is counted as a security event.');
            }
        }
        $counted = count($this->refused->counted);
        $this->assertSame($this->ordered($made, ['currentEveryone']), $this->listed([], '&status=current', $made));
        $this->assertSame($this->ordered($made, ['currentEveryone', 'currentSignedIn']), $this->listed($member, '&status=current', $made));
        $this->assertSame($this->ordered($made, ['scheduled']), $this->listed($reader, '&status=scheduled', $made));
        $this->assertSame($this->ordered($made, ['currentEveryone', 'currentSignedIn']), $this->listed($reader, '&status=current', $made));
        $this->assertSame($this->ordered($made, ['endedByItsEnd']), $this->listed($reader, '&status=ended', $made));
        $this->assertSame($this->ordered($made, ['endedByRetire']), $this->listed($reader, '&status=ended&retired=true', $made));
        $this->assertCount($counted, $this->refused->counted, 'A list given is counted as nothing.');
    }

    public function test_the_list_is_ordered_by_start_and_each_filter_agrees_with_the_status_the_read_gives(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = $this->fiveAnnouncements($admin);
        [, $reader] = $this->signedIn([Permission::MessagesBroadcastView]);

        $listed = $this->listed($reader, '', $made);

        $this->assertSame([$made['scheduled'], $made['currentSignedIn'], $made['currentEveryone'], $made['endedByItsEnd']], $listed, 'The newest start first, then the newest made.');
        foreach (['scheduled', 'current', 'ended'] as $status) {
            foreach ([...$this->listed($reader, '&status='.$status, $made), ...$this->listed($reader, '&retired=true&status='.$status, $made)] as $id) {
                $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $reader)->assertStatus(200)->assertJsonPath('status', $status);
            }
        }
    }

    public function test_it_is_current_from_the_exact_start_and_ended_from_the_exact_end_in_the_read_and_each_filter(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        [, $member] = $this->signedIn();
        $startsAt = $this->now()->addHour();
        $endsAt = $startsAt->addHour();
        $id = (string) $this->announce($admin, ['websiteVisibility' => 'everyone', 'startsAt' => $this->moment($startsAt), 'endsAt' => $this->moment($endsAt)])->assertStatus(201)->json('id');
        $standing = function (string $status) use ($id, $admin, $member): void {
            $this->callOperation('GET', '/api/v1/announcements/'.$id, headers: $admin)->assertStatus(200)->assertJsonPath('status', $status);
            foreach (['scheduled', 'current', 'ended'] as $filter) {
                $listed = in_array($id, $this->listed($admin, '&status='.$filter, ['it' => $id]), true);
                $this->assertSame($filter === $status, $listed, "The {$filter} filter, when it is {$status}.");
            }
            $this->callOperation('GET', '/api/v1/announcements/'.$id)->assertStatus($status === 'current' ? 200 : 403);
            $this->assertSame($status === 'current', $this->listed($member, '', ['it' => $id]) === [$id]);
        };

        $this->travelTo($startsAt->subMicrosecond());
        $standing('scheduled');
        $this->travelTo($startsAt);
        $standing('current');
        $this->travelTo($endsAt->subMicrosecond());
        $standing('current');
        $this->travelTo($endsAt);
        $standing('ended');
    }

    public function test_the_if_match_answer_of_a_change_agrees_with_the_read(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = $this->fiveAnnouncements($admin);

        foreach (['scheduled', 'currentSignedIn', 'endedByItsEnd', 'endedByRetire'] as $name) {
            $path = '/api/v1/announcements/'.$made[$name];
            $tag = (string) $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->json('etag');
            $response = $this->callOperation('PATCH', $path, ['websiteVisibility' => 'everyone'], [...$admin, 'If-Match' => $tag]);
            // The tag the read gave passes the check, so what is answered is the change's own.
            str_starts_with($name, 'ended') ? $response->assertStatus(409)->assertJsonPath('error.code', 'announcementEnded') : $response->assertStatus(200)->assertJsonPath('websiteVisibility', 'everyone');
            $this->callOperation('PATCH', $path, ['websiteVisibility' => 'signedIn'], [...$admin, 'If-Match' => '"r00000000000000000000000000000000"'])->assertStatus(412);
        }
    }

    /**
     * Five announcements, one of each standing: scheduled to start in two days and shown to everyone;
     * current and shown to everyone; current and shown to those signed in; ended by its end; ended by being
     * retired. Their ids by those names.
     *
     * @param  array<string, string>  $admin  The poster's headers.
     * @return array<string, string>
     */
    private function fiveAnnouncements(array $admin): array
    {
        $book = $this->app->make(AnnouncementRepository::class);
        $now = $this->now();
        $ended = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->post(
            new AnnouncementWriting('Notice ended', 'It ran last week.', $now->subDays(9), $now->subDays(2), AnnouncementWebsiteVisibility::Everyone, [], []),
            ActedBy::system(),
            static fn (Broadcast $broadcast): ?Refusal => null,
        ));
        $this->assertInstanceOf(Announcement::class, $ended);
        $made = [
            'endedByItsEnd' => $this->keep($ended)->public_id,
            'currentEveryone' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201)->json('id'),
            'currentSignedIn' => (string) $this->announce($admin, ['websiteVisibility' => 'signedIn'])->assertStatus(201)->json('id'),
            'endedByRetire' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone'])->assertStatus(201)->json('id'),
            'scheduled' => (string) $this->announce($admin, ['websiteVisibility' => 'everyone', 'startsAt' => $this->moment($now->addDays(2))])->assertStatus(201)->json('id'),
        ];
        $this->callOperationFromRead('DELETE', '/api/v1/announcements/'.$made['endedByRetire'], headers: $admin)->assertStatus(200)->assertJsonPath('status', 'ended');

        return $made;
    }

    /**
     * The ids of the announcements named, in the list's order: the newest start first, then the newest made.
     *
     * @param  array<string, string>  $made  The test's announcements, by name.
     * @param  list<string>  $names  The names.
     * @return list<string>
     */
    private function ordered(array $made, array $names): array
    {
        $ids = array_map(static fn (string $name): string => $made[$name], $names);

        return array_values(array_map(strval(...), (new Announcement)->newQuery()->whereIn('public_id', $ids)->orderByDesc('starts_at')->orderByDesc('id')->pluck('public_id')->all()));
    }

    /**
     * The ids of the test's announcements a caller's list gives, in its order, every page read.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @param  string  $query  More of the query, begun with `&`.
     * @param  array<string, string>  $made  The test's announcements, by name.
     * @return list<string>
     */
    private function listed(array $headers, string $query, array $made): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/announcements?limit=200'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return array_values(array_intersect(array_map(strval(...), $ids), $made));
    }
}
