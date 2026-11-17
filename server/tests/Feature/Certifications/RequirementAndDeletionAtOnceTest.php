<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Models\Certifications\Certification;
use App\Models\Tools\ToolCertification;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ConcurrentRequirement;

/**
 * A certification deleted and put on a tool's list at the same moment, each in a process of its own,
 * released together from a gate (docs/design.md CERT-2, CERT-1): each takes the certification's row for
 * update, so one goes first and the other is refused, and no tool ever requires a deleted certification.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RequirementAndDeletionAtOnceTest extends CertificationsTestCase
{
    public function test_a_deletion_and_a_requirement_at_once_leave_no_tool_requiring_a_deleted_certification(): void
    {
        $admin = $this->keeper();
        $tool = $this->tool($admin['headers'], $this->area($admin['headers']));
        $id = $this->certification($admin['headers']);
        $gate = 'test.gate:requirement-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $senders = [];
        foreach (['delete', 'require'] as $act) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentRequirement::command($act, $id, $tool, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $senders[$act] = [$process, $pipes];
        }
        foreach ($senders as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A sender did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($senders as $act => [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A sender failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[$act] = $answer;
        }

        $certification = $this->stored(Certification::class)->where('public_id', $id)->sole();
        $required = $this->stored(ToolCertification::class)->where('certification_id', $certification->id)->exists();
        $this->assertContains($answers, [['delete' => 'done', 'require' => 'unknownReference'], ['delete' => 'certificationInUse', 'require' => 'done']]);
        $this->assertSame($certification->retired_at === null, $required, 'Required while not deleted, or deleted and required by none.');
    }
}
