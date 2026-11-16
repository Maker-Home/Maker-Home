<?php

declare(strict_types=1);

namespace App\Jobs\Payments;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Payments\ChargeWorker;

/**
 * Tell again what follows a charge that succeeded, where telling it failed (docs/design.md PAY-16, PAY-21):
 * pushed in the transaction that recorded the payment, so it is there once that commits, and by the job
 * that settles charges for a charge settled long ago whose follow-up is not recorded as told. It is tried
 * five times, 60 seconds apart and then twice as long each time, each under the charge's lock and only
 * while the follow-up is not recorded as told, so a confirmation is sent once. After the last it is a
 * failed job a person can see and try again. It carries the charge's id and nothing else.
 */
final class TellChargeFollowUp extends QueuedJob
{
    /** The wait before the second try, in seconds; each try after waits twice the one before. */
    public const int FIRST_WAIT_SECONDS = 60;

    /**
     * @param  string  $chargeId  The charge's public id.
     */
    public function __construct(public readonly string $chargeId) {}

    /**
     * Tell it once; where it throws, put it back for its next try, until the last.
     *
     * @param  ChargeWorker  $worker  Tells it under the charge's lock.
     *
     * @throws \Throwable What the follow-up threw, on the last try.
     */
    public function handle(ChargeWorker $worker): void
    {
        try {
            $worker->tellAgain($this->chargeId);
        } catch (\Throwable $thrown) {
            $tried = $this->attempts();
            if ($tried >= $this->tries()) {
                throw $thrown;
            }
            $this->release(self::waitAfter($tried));
        }
    }

    /**
     * The seconds to wait after a failed try before the next.
     *
     * @param  int  $tried  How many tries were made, from 1.
     */
    public static function waitAfter(int $tried): int
    {
        return self::FIRST_WAIT_SECONDS * 2 ** max(0, $tried - 1);
    }
}
