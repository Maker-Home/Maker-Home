<?php

/*
 * What each instructor earned, for a class whose attendance was submitted while the tables of earnings
 * were not there yet (docs/design.md INS-4): the class kept its arrangement and got no line. A deferred
 * step pushes the job that works a class out, for each submitted class that kept an arrangement and has
 * no line, so it gets its `pay` lines as any class does. Run again it pushes the job again for a class
 * still without a line, and the job, under the class's lock, writes a class's lines once.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Jobs\InstructorPay\WorkOutPersonEarnings;
use App\Support\Database\DeferredStep;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration implements HasDeferredSteps
{
    /** How many classes one job names. */
    private const int CLASSES_PER_JOB = 100;

    /**
     * Nothing at once: the work is the deferred step.
     */
    public function up(): void {}

    /**
     * Push the job for each submitted class that kept an arrangement and has no line.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::closure('Work out what the instructors earned for classes submitted before earnings were kept', static function (ConnectionInterface $connection): void {
                // A step deferred runs after every migration, so it reads the tables as they are named then.
                $ids = array_values(array_map(strval(...), $connection->table('sessions')->whereNotNull('attendance_submitted_at')
                    ->whereIn('id', $connection->table('session_submitted_pay_arrangements')->select('session_id'))
                    ->whereNotIn('id', $connection->table('person_earnings')->select('session_id'))
                    ->orderBy('id')->pluck('public_id')->all()));
                $jobs = app(Dispatcher::class);
                foreach (array_chunk($ids, self::CLASSES_PER_JOB) as $chunk) {
                    $jobs->dispatch(new WorkOutPersonEarnings($chunk));
                }
            }),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
