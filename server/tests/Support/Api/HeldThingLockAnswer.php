<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\PathRecordAnswer;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use Tests\Support\Api\Operations\RunAgainScript;

/**
 * The answer of `heldThingId` an `If-Match` is compared with, for the rename of a held thing: its lock fails with
 * a deadlock as many times as the script says, and it then gives the caller no answer, so the caller is asked no
 * tag.
 */
final readonly class HeldThingLockAnswer implements PathRecordAnswer
{
    /**
     * @param  RunAgainScript  $script  How many times the lock fails.
     */
    public function __construct(private RunAgainScript $script) {}

    /**
     * Fail as the script says, or give no answer.
     *
     * @param  ResolvedPath  $path  The path's records.
     * @param  Caller  $caller  The caller.
     *
     * @throws \PDOException While the script has failures left.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?object
    {
        if ($this->script->lockFailures > 0) {
            $this->script->lockFailures--;
            $failure = new \PDOException('SQLSTATE[40P01]: the test\'s failure on purpose');
            $failure->errorInfo = ['40P01', 7, 'the test\'s failure on purpose'];

            throw $failure;
        }

        return null;
    }
}
