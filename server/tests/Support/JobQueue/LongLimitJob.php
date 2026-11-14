<?php

declare(strict_types=1);

namespace Tests\Support\JobQueue;

use App\Jobs\JobQueue\QueuedJob;
use Illuminate\Queue\Attributes\Timeout;

/**
 * A queued job for the tests that declares a time limit of its own longer than the stuck job watch's
 * default, as an import run does, and does nothing: a test takes it as a worker would and never runs it.
 */
#[Timeout(self::TIMEOUT_SECONDS)]
final class LongLimitJob extends QueuedJob
{
    /** The job's own limit, in seconds: half an hour. */
    public const int TIMEOUT_SECONDS = 1800;

    /**
     * Do nothing.
     */
    public function handle(): void {}
}
