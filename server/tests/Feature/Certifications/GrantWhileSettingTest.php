<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\CertificationHolding;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Permissions\CertificationSourcesTestCase;
use Tests\Support\Certifications\GrantWhileSetting;

/**
 * A grant by hand sent while what the certification carries is being set, in a process of its own
 * (docs/design.md PRM-7, CERT-4): the grant takes the certification's row for share, so it waits until the
 * set commits and is judged by what it carries then. A set that makes it carry a permission the granter
 * holds by no role refuses the grant, so nobody becomes a holder the guard never vetted.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class GrantWhileSettingTest extends CertificationSourcesTestCase
{
    public function test_a_grant_sent_while_a_set_is_open_waits_for_it_and_is_judged_by_it(): void
    {
        $certification = $this->carrying([]);
        [$granter] = $this->signedIn([Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView]);
        $person = $this->people->person();
        $gate = 'test.gate:grantWhileSetting-'.bin2hex(random_bytes(4));
        $gatekeeper = self::connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $setter = self::connection();
        $setter->beginTransaction();
        // The set takes the certification's row, as setting what it carries does, and gives it a permission the granter does not hold.
        $setter->prepare('UPDATE certifications SET updated_at = now() WHERE id = ?')->execute([$certification->id]);
        $setter->prepare('INSERT INTO certification_permissions (public_id, certification_id, permission, created_at, updated_at) VALUES (?, ?, ?, now(), now())')
            ->execute(['grant-while-setting-'.bin2hex(random_bytes(6)), $certification->id, Permission::EventsSessionView->value]);
        $process = proc_open([PHP_BINARY, '-r', GrantWhileSetting::command($person->public_id, $granter->public_id, $certification->public_id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The grant did not get ready.');

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'");
        $deadline = microtime(true) + 30.0;
        $waited = false;
        while (microtime(true) < $deadline) {
            $waiting->execute();
            if ((int) $waiting->fetchColumn() > 0) {
                $waited = true;

                break;
            }
            $read = [$pipes[1]];
            $none = null;
            if (stream_select($read, $none, $none, 0, 50000) > 0) {
                break;
            }
        }
        $setter->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The grant failed: {$answer} {$errors}");

        $this->assertTrue($waited, "The grant did not wait for the set: {$answer}");
        $this->assertSame('permissionNotHeld', $answer);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    /**
     * A connection of its own to the run's database.
     */
    private static function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
