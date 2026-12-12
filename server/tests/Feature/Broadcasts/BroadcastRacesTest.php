<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Enums\Catalogue\Permission;
use App\Models\Broadcasts\Broadcast;
use App\Models\Notifications\Message;
use App\Services\Broadcasts\BroadcastPathResolver;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Broadcasts\BroadcastChange;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Broadcasts\BroadcastChangedAfterRead;
use Tests\Support\Broadcasts\ConcurrentBroadcastAct;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Acts on one broadcast's send at the same moment (docs/design.md MSG-4, MSG-8): each runs in a process of its
 * own, released together from a gate, so they truly meet. Two runs of the pace at once start the send once
 * and reach each recipient once; a cancel beside the start leaves either a draft that sent nothing or a
 * canceled send whose messages are never handed over. A change of a broadcast that lands just after a send
 * read it, before its permission and its checks are asked, is judged with the send, so a holder limited to
 * one list never sets a send beyond it. A sender who may not view broadcasts drew no version and is asked no tag, and the
 * send's own check under the broadcast's lock still refuses a send the change left without what it needs.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class BroadcastRacesTest extends BroadcastsTestCase
{
    public function test_two_runs_at_once_start_a_send_once_and_reach_each_recipient_once(): void
    {
        $list = $this->lists->subscribed();
        $addresses = [$this->lists->subscribedTo($list)->address, $this->lists->subscribedTo($list)->address, $this->lists->subscribedTo($list)->address];
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->subMinute()->toImmutable());

        $responses = $this->together($broadcast, [ConcurrentBroadcastAct::RUN, ConcurrentBroadcastAct::RUN]);

        $this->assertContains('ran', $responses);
        $this->assertSame(3, DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id)->count(), 'The recipients are written once.');
        $messages = $this->messagesOf($broadcast);
        $this->assertSame($addresses, array_map(static fn (Message $message): string => (string) $message->address, $messages), 'Each recipient is reached once.');
        $this->work($broadcast);
        $this->assertCount(3, $this->carried());
    }

    public function test_a_cancel_beside_the_start_of_a_send_leaves_nothing_handed_over(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->subMinute()->toImmutable());

        $responses = $this->together($broadcast, [ConcurrentBroadcastAct::RUN, ConcurrentBroadcastAct::CANCEL]);
        $this->work($broadcast);

        $status = (new Broadcast)->newQuery()->whereKey($broadcast->id)->firstOrFail()->status()->value;
        $this->assertContains($status, ['draft', 'canceled']);
        $this->assertContains($status, $responses, 'The cancel answers what it left.');
        $this->assertSame([], $this->carried(), 'Nothing is handed over once the send is canceled.');
        if ($status === 'draft') {
            $this->assertSame([], $this->messagesOf($broadcast), 'A send canceled before it started reached nobody.');
        }
    }

    public function test_a_change_of_lists_beside_a_limited_holder_s_send_never_orders_a_send_beyond_the_limit(): void
    {
        $mine = $this->lists->subscribed();
        $theirs = $this->lists->subscribed();
        [, $as] = $this->limitedSender($mine);
        $broadcast = $this->broadcasts->draft([$mine]);
        $this->changedAfterRead(new BroadcastChange(listIds: [$mine->public_id, $theirs->public_id]));

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(403)->assertJsonPath('error.permission', 'messages.broadcast.send');

        $this->assertNull(DB::table('broadcasts')->where('id', $broadcast->id)->value('send_at'), 'No send is set to a list beyond the limit.');
        $this->assertSame(2, DB::table('broadcast_lists')->where('broadcast_id', $broadcast->id)->count(), 'The change beside it stands.');
    }

    public function test_a_change_beside_a_send_is_judged_with_it(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()]);
        $this->changedAfterRead(new BroadcastChange(changesLongVersion: true, longVersion: null));

        // The send was asked from the version read before the change, so its tag no longer holds.
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertNull(DB::table('broadcasts')->where('id', $broadcast->id)->value('send_at'), 'No email is set to go without its long version.');
    }

    public function test_a_change_beside_a_send_by_a_sender_who_may_not_view_broadcasts_is_judged_with_the_send(): void
    {
        // A role that gives the send gives the view beside it; a key is given the send alone.
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]));
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()]);
        $this->changedAfterRead(new BroadcastChange(changesLongVersion: true, longVersion: null));

        // The sender drew no version and is asked no tag, so the send's own check under the broadcast's lock judges it.
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion']]]);

        $this->assertNull(DB::table('broadcasts')->where('id', $broadcast->id)->value('send_at'), 'No email is set to go without its long version.');
        $this->assertSame([], $this->messagesOf($broadcast), 'Nothing is sent.');
        $this->assertSame([], $this->carried(), 'Nothing is handed over.');
    }

    /**
     * Make every broadcast the path names be changed just after it is read, before the permission step and
     * the operation, as a change sent at the same moment would land.
     *
     * @param  BroadcastChange  $change  The change.
     */
    private function changedAfterRead(BroadcastChange $change): void
    {
        $this->app->bind(BroadcastPathResolver::class, fn (): BroadcastChangedAfterRead => new BroadcastChangedAfterRead($this->app->make(BroadcastRepository::class), $change));
    }

    /**
     * Act on one broadcast in several processes, released together, and give what each printed.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  list<string>  $acts  Each process's act.
     * @return list<string>
     */
    private function together(Broadcast $broadcast, array $acts): array
    {
        $gate = 'test.gate:broadcast-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($acts as $act) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBroadcastAct::command($act, $broadcast->public_id, now()->format('U.u'), $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
