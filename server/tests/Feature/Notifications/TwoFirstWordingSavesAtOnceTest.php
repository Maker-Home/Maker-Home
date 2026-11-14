<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Notifications\WordingVersion;
use App\Services\Notifications\NotificationWordings;
use App\Support\Notifications\NotificationCatalogue;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Notifications\ConcurrentWordingSave;

/**
 * Two admins saving the same version of one notification at the same moment, where no wording of it is
 * kept yet (docs/design.md NTF-1, D201): each save runs in a process of its own, released together from
 * a gate, so their writes truly meet. Both are taken, the second over the first, and neither is answered
 * with a database error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoFirstWordingSavesAtOnceTest extends NotificationsTestCase
{
    public function test_two_first_saves_of_one_version_at_once_are_both_taken_and_keep_one_row(): void
    {
        $key = 'security.roleEnded';
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);
        $wordings = $this->app->make(NotificationWordings::class);
        $this->asJob(function () use ($wordings, $entry): void {
            $this->assertTrue($wordings->change($entry, [$entry->defaultWording(WordingVersion::Short)], null), 'The wording starts as its default, with no row.');
        });
        $gate = 'test.gate:wordingSaves-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $saves = [];
        foreach (['A role you held ended at {when}.', 'Hello {name}. A role of yours ended at {when}.'] as $body) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentWordingSave::command($gate, $key, $body)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $saves[] = [$process, $pipes];
        }
        foreach ($saves as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A save did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($saves as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A save failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        $this->assertSame(['changed', 'changed'], $outcomes);
        $this->assertSame(1, DB::table('notification_wordings')->where('notification_key', $key)->where('version', 'short')->count(), 'One row holds the version.');
    }
}
