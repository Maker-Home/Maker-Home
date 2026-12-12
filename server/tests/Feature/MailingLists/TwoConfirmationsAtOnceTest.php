<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\MailingLists\ConcurrentConfirmation;

/**
 * Two presses of one sign-up's confirming link sent together (docs/design.md MSG-3, SEC-32): each runs in a
 * process of its own, released together from a gate, so they truly meet. The link works once, used up by
 * its act: the request is confirmed once, the address is subscribed once, and both presses are answered
 * with the one subscription.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoConfirmationsAtOnceTest extends MailingListsTestCase
{
    public function test_two_presses_at_once_confirm_once(): void
    {
        $list = $this->lists->subscribed();
        [$request] = $this->lists->signUp($list);

        $responses = $this->runTogether($request->public_id, 2);

        $made = DB::table('list_subscriptions')->where('list_subscription_request_id', $request->id)->pluck('public_id')->all();
        $this->assertCount(1, $made, 'The request is confirmed once.');
        $this->assertSame([$made[0], $made[0]], $responses, 'Both presses are answered with the one subscription.');
        $this->assertSame(1, DB::table('list_subscriptions')->where('mailing_list_id', $list->id)->where('message_address_id', $request->message_address_id)->count());
    }

    /**
     * Confirm one request in several processes, released together, and give what each printed.
     *
     * @param  string  $requestId  The request's public id.
     * @param  int  $times  How many presses.
     * @return list<string>
     */
    private function runTogether(string $requestId, int $times): array
    {
        $gate = 'test.gate:confirmation-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        for ($count = 0; $count < $times; $count++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentConfirmation::command($requestId, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
