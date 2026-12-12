<?php

declare(strict_types=1);

namespace Tests\Unit\JobQueue;

use App\Support\JobQueue\QueuedJobDetails;
use PHPUnit\Framework\TestCase;

/**
 * The facts the queue keeps in a job's payload (docs/design.md section 5.5, LOG-2): read back only when
 * whole, with ids that are public ids, and the type made from Laravel's name for the job.
 */
final class QueuedJobDetailsTest extends TestCase
{
    public function test_the_facts_are_read_back_as_written_with_the_failure_added(): void
    {
        $details = new QueuedJobDetails('Kq7mZx2NvR9tLb4WpY8sHd', 'sendMessage', 'R3questId0000000000001', 'P3rsonActing000000000a', null);
        $failed = $details->withFailure(5, 'RuntimeException: It broke.');
        $payload = [QueuedJobDetails::PAYLOAD_KEY => $failed->toArray()];

        $this->assertEquals($failed, QueuedJobDetails::fromPayload($payload));
        $this->assertArrayNotHasKey('attempts', $details->toArray());
        $this->assertArrayNotHasKey('lastError', $details->toArray());
        $this->assertEquals($details, $failed->beforeFailure());
    }

    public function test_the_block_opens_with_fixed_text_up_to_the_id(): void
    {
        $details = new QueuedJobDetails('Kq7mZx2NvR9tLb4WpY8sHd', 'sendMessage', null, null, null);
        $text = (string) json_encode(['job' => 'x', QueuedJobDetails::PAYLOAD_KEY => $details->toArray()]);

        $this->assertStringContainsString(QueuedJobDetails::opening('Kq7mZx2NvR9tLb4WpY8sHd').',"type":"sendMessage"', $text);
        $this->assertStringContainsString(QueuedJobDetails::opening(), $text);
    }

    public function test_a_payload_without_whole_facts_has_none_and_a_bad_id_is_dropped(): void
    {
        $this->assertNull(QueuedJobDetails::fromPayload([]));
        $this->assertNull(QueuedJobDetails::fromPayload([QueuedJobDetails::PAYLOAD_KEY => ['id' => 'short', 'type' => 'x']]));
        $details = QueuedJobDetails::fromPayload([QueuedJobDetails::PAYLOAD_KEY => ['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'type' => 'x', 'requestId' => 'not an id', 'forPersonId' => 7]]);
        $this->assertNotNull($details);
        $this->assertSame([null, null], [$details->requestId, $details->forPersonId]);
    }

    public function test_the_type_is_the_short_class_name_in_lower_camel_case(): void
    {
        $this->assertSame(['purgeSecurityEvents', 'closure', 'deliverHook'], [
            QueuedJobDetails::typeOf('App\Jobs\RateLimits\PurgeSecurityEvents'),
            QueuedJobDetails::typeOf('Closure'),
            QueuedJobDetails::typeOf('DeliverHook'),
        ]);
    }
}
