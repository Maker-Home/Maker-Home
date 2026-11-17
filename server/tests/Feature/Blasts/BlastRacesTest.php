<?php

declare(strict_types=1);

namespace Tests\Feature\Blasts;

use App\Models\Blasts\Blast;
use App\Models\Notifications\Message;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Blasts\ConcurrentBlastAct;

/**
 * Acts on one blast's send at the same moment (docs/design.md MSG-4, MSG-8): each runs in a process of its
 * own, released together from a gate, so they truly meet. Two runs of the pace at once start the send once
 * and reach each recipient once; a cancel beside the start leaves either a draft that sent nothing or a
 * canceled send whose messages are never handed over.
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
            $process = proc_open([PHP_BINARY, '-r', ConcurrentBlastAct::command($act, $blast->public_id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
