<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Support\Tasks\FaultFingerprints;
use PHPUnit\Framework\TestCase;

/**
 * The fingerprint of a fault (docs/design.md QUE-2, LOG-5): a logged error's message keeps its words and
 * the class of its failure, and loses its ids, numbers, quoted words and addresses, so its repeats share
 * it; a failed job's and a scheduled run's never carry the occurrence's id.
 */
final class FaultFingerprintsTest extends TestCase
{
    public function test_a_messages_variable_parts_are_taken_out_and_its_words_kept(): void
    {
        $cases = [
            'numbers' => ['Could not reach the chat service: connection timed out after 30 s', 'Could not reach the chat service: connection timed out after # s'],
            'a quoted word' => ['No such registration "h4Tq9ZsLw2RxK7nVb5McJp"', 'No such registration #'],
            'a single-quoted word' => ["The setting 'organizationName' is empty", 'The setting # is empty'],
            'an id of the system' => ['The class h4Tq9ZsLw2RxK7nVb5McJp has no room', 'The class # has no room'],
            'an email address' => ['Mail to member@example.org bounced', 'Mail to # bounced'],
            'a UUID' => ['The job 6f1c2a4e-1b2c-4d5e-8f90-123456789abc stopped', 'The job # stopped'],
            'a long run of hexadecimal' => ['The token deadbeefcafe0011 was refused', 'The token # was refused'],
            'runs of space' => ["The sample   failed\n  again", 'The sample failed again'],
            'words alone' => ['The backup is stale', 'The backup is stale'],
        ];

        foreach ($cases as $case => [$message, $normal]) {
            $this->assertSame($normal, FaultFingerprints::normal($message), $case);
        }
    }

    public function test_a_logged_errors_repeats_share_its_fingerprint_and_its_failures_class_and_words_tell_it_apart(): void
    {
        $failure = static fn (string $class): array => ['exception' => ['failure' => $class, 'message' => 'The sample failure.']];
        $one = FaultFingerprints::ofLogLine('Could not save row 12 of "people"', $failure('PDOException'));
        $repeat = FaultFingerprints::ofLogLine('Could not save row 40 of "events"', $failure('PDOException'));
        $otherSession = FaultFingerprints::ofLogLine('Could not save row 12 of "people"', $failure('LogicException'));
        $otherWords = FaultFingerprints::ofLogLine('Could not read row 12 of "people"', $failure('PDOException'));

        $this->assertSame($one, $repeat);
        $this->assertNotSame($one, $otherSession);
        $this->assertNotSame($one, $otherWords);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $one);
    }

    public function test_a_failed_jobs_and_a_scheduled_runs_fingerprint_never_carry_the_occurrences_id(): void
    {
        $job = FaultFingerprints::ofFailedJob('sendNotification', "RuntimeException: The transport refused message h4Tq9ZsLw2RxK7nVb5McJp in /app/Send.php:12\nStack trace:\n#0 one");
        $jobAgain = FaultFingerprints::ofFailedJob('sendNotification', "RuntimeException: The transport refused message Zx81Lm2Qa9Ws4Ed6Rf7Tg3 in /app/Send.php:12\nStack trace:\n#0 two");
        $scheduled = FaultFingerprints::ofLogLine('The run 77 of the sample export failed', ['job' => 'scheduledJob:h4Tq9ZsLw2RxK7nVb5McJp']);
        $scheduledAgain = FaultFingerprints::ofLogLine('The run 78 of the sample export failed', ['job' => 'scheduledJob:h4Tq9ZsLw2RxK7nVb5McJp']);
        $otherSchedule = FaultFingerprints::ofLogLine('The run 77 of the sample export failed', ['job' => 'scheduledJob:Zx81Lm2Qa9Ws4Ed6Rf7Tg3']);
        $queued = FaultFingerprints::ofLogLine('The sample export failed', ['job' => 'sendNotification:h4Tq9ZsLw2RxK7nVb5McJp']);
        $queuedAgain = FaultFingerprints::ofLogLine('The sample export failed', ['job' => 'sendNotification:Zx81Lm2Qa9Ws4Ed6Rf7Tg3']);

        $this->assertSame($job, $jobAgain, 'Two jobs of one name that failed alike are one fault.');
        $this->assertSame($scheduled, $scheduledAgain, 'Two runs of one scheduled job that failed alike are one fault.');
        $this->assertNotSame($scheduled, $otherSchedule, 'The scheduled job is part of the key.');
        $this->assertSame($queued, $queuedAgain, 'A queued job\'s id in the line is the occurrence, not the fault.');
    }
}
