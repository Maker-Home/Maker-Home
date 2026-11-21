<?php

declare(strict_types=1);

namespace Tests\Feature\Blasts;

use App\Enums\Catalogue\Permission;
use App\Models\Blasts\Blast;
use App\Models\Notifications\Message;
use App\Services\Blasts\BlastBook;
use App\Services\Blasts\BlastPathResolver;
use App\Support\Blasts\BlastChange;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Blasts\BlastChangedAfterRead;
use Tests\Support\Blasts\ConcurrentBlastAct;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Acts on one blast's send at the same moment (docs/design.md MSG-4, MSG-8): each runs in a process of its
 * own, released together from a gate, so they truly meet. Two runs of the pace at once start the send once
 * and reach each recipient once; a cancel beside the start leaves either a draft that sent nothing or a
 * canceled send whose messages are never handed over. A change of a blast that lands just after a send
 * read it, before its permission and its checks are asked, is judged with the send, so a holder limited to
 * one list never sets a send beyond it. A sender who may not view blasts drew no version and is asked no tag, and the
 * send's own check under the blast's lock still refuses a send the change left without what it needs.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class BlastRacesTest extends BlastsTestCase
{
    public function test_two_runs_at_once_start_a_send_once_and_reach_each_recipient_once(): void
    {
        $list = $this->lists->subscribed();
        $addresses = [$this->lists->subscribedTo($list)->address, $this->lists->subscribedTo($list)->address, $this->lists->subscribedTo($list)->address];
        $blast = $this->blasts->ordered($this->blasts->draft([$list]), now()->subMinute()->toImmutable());

        $answers = $this->together($blast, [ConcurrentBlastAct::RUN, ConcurrentBlastAct::RUN]);

        $this->assertContains('ran', $answers);
        $this->assertSame(3, DB::table('blast_recipients')->where('blast_id', $blast->id)->count(), 'The recipients are written once.');
        $messages = $this->messagesOf($blast);
        $this->assertSame($addresses, array_map(static fn (Message $message): string => (string) $message->address, $messages), 'Each recipient is reached once.');
        $this->work($blast);
        $this->assertCount(3, $this->carried());
    }

    public function test_a_cancel_beside_the_start_of_a_send_leaves_nothing_handed_over(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        $blast = $this->blasts->ordered($this->blasts->draft([$list]), now()->subMinute()->toImmutable());

        $answers = $this->together($blast, [ConcurrentBlastAct::RUN, ConcurrentBlastAct::CANCEL]);
        $this->work($blast);

        $status = (new Blast)->newQuery()->whereKey($blast->id)->firstOrFail()->status()->value;
        $this->assertContains($status, ['draft', 'canceled']);
        $this->assertContains($status, $answers, 'The cancel answers what it left.');
        $this->assertSame([], $this->carried(), 'Nothing is handed over once the send is canceled.');
        if ($status === 'draft') {
            $this->assertSame([], $this->messagesOf($blast), 'A send canceled before it started reached nobody.');
        }
    }

    public function test_a_change_of_lists_beside_a_limited_holder_s_send_never_orders_a_send_beyond_the_limit(): void
    {
        $mine = $this->lists->subscribed();
        $theirs = $this->lists->subscribed();
        [, $as] = $this->limitedSender($mine);
        $blast = $this->blasts->draft([$mine]);
        $this->changedAfterRead(new BlastChange(listIds: [$mine->public_id, $theirs->public_id]));

        $this->callOperationFromRead('PUT', '/api/v1/blasts/'.$blast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(403)->assertJsonPath('error.permission', 'messages.blast.send');

        $this->assertNull(DB::table('blasts')->where('id', $blast->id)->value('send_at'), 'No send is set to a list beyond the limit.');
        $this->assertSame(2, DB::table('blast_lists')->where('blast_id', $blast->id)->count(), 'The change beside it stands.');
    }

    public function test_a_change_beside_a_send_is_judged_with_it(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $blast = $this->blasts->draft([$this->lists->subscribed()]);
        $this->changedAfterRead(new BlastChange(changesLongVersion: true, longVersion: null));

        // The send was asked from the version read before the change, so its tag no longer holds.
        $this->callOperationFromRead('PUT', '/api/v1/blasts/'.$blast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertNull(DB::table('blasts')->where('id', $blast->id)->value('send_at'), 'No email is set to go without its long version.');
    }

    public function test_a_change_beside_a_send_by_a_sender_who_may_not_view_blasts_is_judged_with_the_send(): void
    {
        // A role that gives the send gives the view beside it; a key is given the send alone.
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MessagesBlastSend]));
        $blast = $this->blasts->draft([$this->lists->subscribed()]);
        $this->changedAfterRead(new BlastChange(changesLongVersion: true, longVersion: null));

        // The sender drew no version and is asked no tag, so the send's own check under the blast's lock judges it.
        $this->callOperationFromRead('PUT', '/api/v1/blasts/'.$blast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['longVersion']]]);

        $this->assertNull(DB::table('blasts')->where('id', $blast->id)->value('send_at'), 'No email is set to go without its long version.');
        $this->assertSame([], $this->messagesOf($blast), 'Nothing is sent.');
        $this->assertSame([], $this->carried(), 'Nothing is handed over.');
    }

    /**
     * Make every blast the path names be changed just after it is read, before the permission step and
     * the operation, as a change sent at the same moment would land.
     *
     * @param  BlastChange  $change  The change.
     */
    private function changedAfterRead(BlastChange $change): void
    {
        $this->app->bind(BlastPathResolver::class, fn (): BlastChangedAfterRead => new BlastChangedAfterRead($this->app->make(BlastBook::class), $change));
    }

    /**
     * Act on one blast in several processes, released together, and give what each printed.
     *
     * @param  Blast  $blast  The blast.
     * @param  list<string>  $acts  Each process's act.
     * @return list<string>
     */
    private function together(Blast $blast, array $acts): array
    {
        $gate = 'test.gate:blast-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($acts as $act) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBlastAct::command($act, $blast->public_id, now()->format('U.u'), $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
