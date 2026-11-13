<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\DeferredStepScheduler;

/**
 * A scheduler of deferred steps that runs nothing and keeps what it was asked, for a test that runs the
 * steps itself.
 */
final class RecordingStepScheduler implements DeferredStepScheduler
{
    /** @var list<array{migration: string, everyStepAgain: bool}> Each request, in order. */
    public array $requests = [];

    /**
     * Keep the request and run nothing.
     *
     * @param  string  $migration  The migration's name.
     * @param  bool  $everyStepAgain  Whether every step was asked for again.
     * @return list<string>
     */
    #[\Override]
    public function schedule(string $migration, bool $everyStepAgain = false): array
    {
        $this->requests[] = ['migration' => $migration, 'everyStepAgain' => $everyStepAgain];

        return ["The deferred steps of {$migration} were not run: the test runs them."];
    }
}
