<?php

declare(strict_types=1);

namespace Tests\Unit\JobQueue;

use App\Support\JobQueue\QueuedJobFacts;
use PHPUnit\Framework\TestCase;

/**
 * The facts the queue keeps in a job's payload (docs/design.md section 5.5, LOG-2): read back only when
 * whole, with ids that are public ids, and the type made from Laravel's name for the job.
 */
final class QueuedJobFactsTest extends TestCase
{
    public function test_the_facts_are_read_back_as_written_with_the_failure_added(): void
    {
        $facts = new QueuedJobFacts('Kq7mZx2NvR9tLb4WpY8sHd', 'sendMessage', 'R3questId0000000000001', 'P3rsonActing000000000a', null);
        $failed = $facts->withFailure(5, 'RuntimeException: It broke.');
        $payload = [QueuedJobFacts::PAYLOAD_KEY => $failed->toArray()];

        $this->assertEquals($failed, QueuedJobFacts::fromPayload($payload));
        $this->assertArrayNotHasKey('attempts', $facts->toArray());
        $this->assertArrayNotHasKey('lastError', $facts->toArray());
        $this->assertEquals($facts, $failed->beforeFailure());
    }

    public function test_the_block_opens_with_fixed_text_up_to_the_id(): void
    {
        $facts = new QueuedJobFacts('Kq7mZx2NvR9tLb4WpY8sHd', 'sendMessage', null, null, null);
        $text = (string) json_encode(['job' => 'x', QueuedJobFacts::PAYLOAD_KEY => $facts->toArray()]);

        $this->assertStringContainsString(QueuedJobFacts::opening('Kq7mZx2NvR9tLb4WpY8sHd').',"type":"sendMessage"', $text);
        $this->assertStringContainsString(QueuedJobFacts::opening(), $text);
    }

    public function test_a_payload_without_whole_facts_has_none_and_a_bad_id_is_dropped(): void
    {
        $this->assertNull(QueuedJobFacts::fromPayload([]));
        $this->assertNull(QueuedJobFacts::fromPayload([QueuedJobFacts::PAYLOAD_KEY => ['id' => 'short', 'type' => 'x']]));
        $facts = QueuedJobFacts::fromPayload([QueuedJobFacts::PAYLOAD_KEY => ['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'type' => 'x', 'requestId' => 'not an id', 'forPersonId' => 7]]);
        $this->assertNotNull($facts);
        $this->assertSame([null, null], [$facts->requestId, $facts->forPersonId]);
    }

    public function test_the_type_is_the_short_class_name_in_lower_camel_case(): void
    {
        $this->assertSame(['purgeSecurityEvents', 'closure', 'deliverHook'], [
            QueuedJobFacts::typeOf('App\Jobs\RateLimits\PurgeSecurityEvents'),
            QueuedJobFacts::typeOf('Closure'),
            QueuedJobFacts::typeOf('DeliverHook'),
        ]);
    }
}
