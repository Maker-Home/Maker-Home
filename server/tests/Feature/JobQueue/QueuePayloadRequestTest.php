<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Enums\LogContextKey;
use App\Services\JobQueue\QueuePayloads;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicIdGenerator;
use Illuminate\Log\Context\Repository;
use Tests\TestCase;

/**
 * A job's payload names the request it was pushed in (`docs/reference/architecture.md`, LOG-2), in a process
 * that outlives one request: a worker takes job after job, each with a Context of its own, while the
 * application keeps what writes the payloads for the whole process.
 */
final class QueuePayloadRequestTest extends TestCase
{
    public function test_a_job_pushed_in_a_later_job_names_that_jobs_request_and_not_the_first_ones(): void
    {
        $payloads = $this->app->make(QueuePayloads::class);
        $ids = $this->app->make(PublicIdGenerator::class);
        $first = $ids->next()->value;
        $later = $ids->next()->value;
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $first);
        $firstDetails = QueuedJobDetails::fromPayload($payloads->additions(['displayName' => 'FirstJob']));

        // As a worker does between two jobs: a new Context, hydrated from the next job's payload.
        $this->app->forgetScopedInstances();
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $later);
        $laterDetails = QueuedJobDetails::fromPayload($payloads->additions(['displayName' => 'LaterJob']));

        $this->assertSame($payloads, $this->app->make(QueuePayloads::class), 'One is kept for the whole process.');
        $this->assertSame($first, $firstDetails?->requestId);
        $this->assertSame($later, $laterDetails?->requestId, 'The job pushed in the later job names its own request.');
    }
}
