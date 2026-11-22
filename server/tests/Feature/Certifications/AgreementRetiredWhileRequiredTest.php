<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Requirements\Requirement;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Certifications\ConcurrentAgreementRequirement;

/**
 * An agreement retired and named by a certification's list of requirements at the same moment, each in a process
 * of its own, released together from a gate (docs/design.md CERT-15): the list's write reads the agreement under a
 * lock its retirement waits on, so one goes first and the other is refused, and no certification ever requires a
 * retired agreement.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AgreementRetiredWhileRequiredTest extends CertificationsTestCase
{
    public function test_a_retirement_and_a_list_naming_the_agreement_at_once_are_never_both_done(): void
    {
        $admin = $this->keeper();
        $agreement = $this->app->make(TestAgreements::class)->create('Agreement '.$this->ids->next()->value, 'The text.');
        $id = $this->certification($admin['headers']);
        $gate = 'test.gate:agreement-requirement-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $senders = [];
        foreach (['retire', 'require'] as $act) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAgreementRequirement::command($act, $agreement->public_id, $id, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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

        $retired = $this->stored(Document::class)->whereKey($agreement->id)->whereNotNull('retired_at')->exists();
        $certification = $this->stored(Certification::class)->where('public_id', $id)->sole();
        $required = $this->stored(Requirement::class)->where('certification_id', $certification->id)->where('document_id', $agreement->id)->exists();
        $this->assertContains($answers, [['retire' => 'done', 'require' => 'unknownReference'], ['retire' => 'documentInUse', 'require' => 'done']]);
        $this->assertNotSame($retired, $required, 'Retired and required by none, or required and not retired.');
    }
}
