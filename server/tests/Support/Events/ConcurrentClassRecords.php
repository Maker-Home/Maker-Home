<?php

declare(strict_types=1);

namespace Tests\Support\Events;

use App\Contracts\ActorContext;
use App\Contracts\EventGround\CourseBook;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Services\Events\ClassRecords;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;

/**
 * A process of its own that runs what the scheduled job of a class's record runs, for the test of a
 * meeting added while it waits (docs/design.md EVT-1): it boots the application afresh against the run's
 * database as the job's own actor, says `ready` on a line of its own, records every batch of the classes
 * over until none is left, and prints how many it recorded.
 */
final class ConcurrentClassRecords
{
    /**
     * The `php -r` code that starts one.
     */
    public static function command(): string
    {
        return 'require "vendor/autoload.php"; \\'.self::class.'::run();';
    }

    /**
     * Boot the application and record the classes over.
     */
    public static function run(): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('scheduledJob:'.RecordWhatClassesRanAt::key())));
        $records = $app->make(ClassRecords::class);
        $courses = $app->make(CourseBook::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        $recorded = 0;
        do {
            $batch = $records->recordSomeOver($courses);
            $recorded += $batch;
        } while ($batch === ClassRecords::BATCH);
        fwrite(STDOUT, (string) $recorded);
    }
}
