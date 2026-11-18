<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\ClassEnding;
use App\Contracts\EventGround\TimedClasses;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\PayAtSubmission;
use App\Services\InstructorPay\PayShareReferenceHolder;
use App\Services\InstructorPay\PayTimedClasses;
use App\Support\EventGround\ClassEndings;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * How the instructors of a class are paid (docs/design.md INS-3): the arrangement of a course and of a
 * class, and each instructor's share of a class. A course and a class answer the arrangement in force,
 * and the events part asks it whether a class is timed.
 *
 * It registers its holder of references to people for a merge, and keeps what is in force for a class as
 * the registrations part submits its attendance. Its paths name a course and a class, which the events
 * part resolves.
 */
final class InstructorPayServiceProvider extends ServiceProvider
{
    /**
     * Keep one answer to whether the tables are there, and fulfil the events part's contract for whether
     * a class is timed.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PayArrangementTables::class);
        $this->app->singleton(TimedClasses::class, PayTimedClasses::class);
    }

    /**
     * Register the part's holder of references to people, and what it keeps as a class ends.
     */
    public function boot(): void
    {
        $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(PayAtSubmission::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PayShareReferenceHolder::class));
    }
}
