<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\ConcurrentKeyCaller;

/**
 * Two calls of one key at the same moment, each in a process of its own, released together from a gate
 * (docs/design.md SEC-28): a new address and its event share one transaction, so two calls from one new
 * address count one event and two calls, and of a key's two first calls from two addresses the second
 * address raises its event, as each new address does.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoFirstCallsAtOnceTest extends IntegrationKeysTestCase
{
    public function test_two_calls_at_once_from_one_new_address_count_one_event_and_two_calls(): void
    {
        $key = $this->newKey();
        $this->app->make(KeyAddresses::class)->count($key, '203.0.113.51');

        $raised = $this->together([[$key, '198.51.100.52'], [$key, '198.51.100.52']]);

        $this->assertSame(1, array_sum($raised));
        $this->assertSame(1, $this->eventsOf($key, '198.51.100.52'));
        $this->assertSame(2, (int) DB::table('key_addresses')->where('integration_key_id', $key->id)->where('address', '198.51.100.52')->sum('calls'));
    }

    public function test_of_two_first_calls_at_once_from_two_addresses_the_second_raises_its_event(): void
    {
        $key = $this->newKey();

        $raised = $this->together([[$key, '198.51.100.61'], [$key, '198.51.100.62']]);

        $this->assertSame(1, array_sum($raised), 'The first address a key calls from raises nothing, and the other is new.');
        $this->assertSame(1, $this->eventsOf($key, '198.51.100.61') + $this->eventsOf($key, '198.51.100.62'));
        $this->assertSame(2, (int) DB::table('key_addresses')->where('integration_key_id', $key->id)->sum('calls'));
    }

    /**
     * A key that has never called.
     */
    private function newKey(): IntegrationKey
    {
        return $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next())->key;
    }

    /**
     * How many events of a new address a key has for an address.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  string  $address  The address.
     */
    private function eventsOf(IntegrationKey $key, string $address): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::KeyNewAddress->value)->where('subject', $key->public_id.' '.$address)->sum('count');
    }

    /**
     * Count calls at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: IntegrationKey, 1: string}>  $calls  Each call's key and address.
     * @return list<int> For each call, 1 where it raised the event of a new address.
     */
    private function together(array $calls): array
    {
        $gate = 'test.gate:keyAddresses-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $callers = [];
        foreach ($calls as [$key, $address]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentKeyCaller::command($gate, $key->public_id, $address)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $callers[] = [$process, $pipes];
        }
        foreach ($callers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A caller did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $raised = [];
        foreach ($callers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A caller failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertMatchesRegularExpression('/^[01]$/', $outcome);
            $raised[] = (int) $outcome;
        }

        return $raised;
    }
}
