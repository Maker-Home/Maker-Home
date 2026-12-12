<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Models\Notifications\ChatAccount;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Notifications\ConcurrentChatTie;

/**
 * Two ties by hand of one free chat account to two people at the same moment (docs/design.md SLK-2,
 * R78): each runs in a process of its own, released together from a gate, so their writes truly meet.
 * One ties it, and the other is answered that the account is taken, never with a database error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoTiesAtOnceTest extends NotificationsTestCase
{
    public function test_two_ties_of_one_free_account_at_once_tie_it_once_and_answer_the_other_as_taken(): void
    {
        $chat = $this->transport(['carriesChat']);
        $first = $this->people->person();
        $second = $this->people->person();
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $gate = 'test.gate:chatTies-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $ties = [];
        foreach ([$first, $second] as $person) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentChatTie::command($gate, $this->folders->root, $chat->id->value, $person->public_id, $account)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $ties[] = [$process, $pipes];
        }
        foreach ($ties as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A tie did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($ties as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A tie failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }
        sort($outcomes);

        $this->assertSame(['chatAccountTaken', 'tied'], $outcomes);
        $holders = array_map(static fn (ChatAccount $tie): int => $tie->person_id, [...$this->app->make(ChatAccounts::class)->getAccounts($first), ...$this->app->make(ChatAccounts::class)->getAccounts($second)]);
        $this->assertCount(1, $holders, 'One of the two holds it.');
    }
}
