<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SignIn\ConcurrentLinkExchange;

/**
 * Two exchanges of one single-purpose link sent together (docs/design.md SEC-32, API-19): each runs in a
 * process of its own, released together from a gate, so they truly meet. Opening a link never uses it
 * up, so both are given a token, each on a session of its own, and each is recorded as an opening; what
 * a link that works once may do once is its act's, which its owner proves.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LinkExchangeRacesTest extends SignInTestCase
{
    public function test_two_exchanges_of_one_link_at_once_both_give_a_token_and_are_both_recorded(): void
    {
        $person = $this->people->person();
        // The recovery part registers its own cases at boot; the test's stand-in, a case that is its person, takes their place.
        $this->swap(LinkSubjects::class, new LinkSubjects);
        $this->swap(SinglePurposeLinkTypes::class, new SinglePurposeLinkTypes);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $this->app->forgetInstance(SinglePurposeLinkRepository::class);
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, static fn (string $id): ?LinkSubject => $id === $person->public_id ? new LinkSubject($person, $person) : null);
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, static fn (string $id): bool => true);
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::PayOverdue, $person->public_id);
        $this->assertIsString($secret);

        $responses = $this->runTogether($secret, 2);

        $this->assertSame(['exchanged', 'exchanged'], $responses);
        $link = DB::table('single_purpose_links')->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->value('id');
        $sessions = DB::table('link_exchanges')->where('single_purpose_link_id', $link)->pluck('sign_in_session_id')->all();
        $this->assertCount(2, $sessions);
        $this->assertCount(2, array_unique($sessions), 'Each exchange made a session of its own.');
    }

    /**
     * Exchange one secret in several processes, released together, and give what each printed.
     *
     * @param  string  $secret  The secret.
     * @param  int  $times  How many exchanges.
     * @return list<string>
     */
    private function runTogether(#[\SensitiveParameter] string $secret, int $times): array
    {
        $gate = 'test.gate:linkExchange-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        for ($count = 0; $count < $times; $count++) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentLinkExchange::command($secret, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
