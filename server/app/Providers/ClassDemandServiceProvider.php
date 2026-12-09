<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassDemand\ClassDemandTaskList;
use App\Services\ClassDemand\CourseDemandReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\ClassDemand\ClassDemandSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * The demand for each course (docs/design.md EVT-18, EVT-20, REP-10): worked out when asked, by
 * {@see ClassDemand}, and never stored.
 *
 * It declares the four settings the demand is judged by, each number with its check, the events role's task list
 * of the courses that need a teacher or are not meeting demand, and the report of the demand for each
 * course over a span of days.
 */
final class ClassDemandServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClassDemand::class);
        $this->app->singleton(ClassDemandTaskList::class);
        $this->app->singleton(CourseDemandReport::class);
    }

    /**
     * Declare the part's settings, task list and report.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ClassDemandSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach ([ClassDemandSettings::THRESHOLD, ClassDemandSettings::CLASSES, ClassDemandSettings::CLASSES_WAITING] as $name) {
            $checks->add($name, SettingChecks::atLeast(1));
        }
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::ClassDemand, 'Class demand', [TaskListKey::ClassDemand->startingRole()], fn (): TaskListReader => $this->app->make(ClassDemandTaskList::class)));
        $this->app->make(ReportDefinitions::class)->add(fn (): ReportDefinition => $this->app->make(CourseDemandReport::class));
    }
}
