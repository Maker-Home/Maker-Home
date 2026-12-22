<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Services\Demand\Demand;
use App\Services\Demand\DemandTaskList;
use App\Services\Demand\ProgramDemandReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Demand\DemandSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * The demand for each program (docs/design.md EVT-18, EVT-20, REP-10): worked out when asked, by
 * {@see Demand}, and never stored.
 *
 * It declares the four settings the demand is judged by, each number with its check, the events role's task list
 * of the programs that need a teacher or have unmet demand, and the report of the demand for each
 * program over a span of days.
 */
final class DemandServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(Demand::class);
        $this->app->singleton(DemandTaskList::class);
        $this->app->singleton(ProgramDemandReport::class);
    }

    /**
     * Declare the part's settings, task list and report.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (DemandSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach ([DemandSettings::THRESHOLD, DemandSettings::CLASSES, DemandSettings::CLASSES_WAITING] as $name) {
            $checks->add($name, SettingChecks::atLeast(1));
        }
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::Demand, 'Class demand', [TaskListKey::Demand->startingRole()], fn (): TaskListReader => $this->app->make(DemandTaskList::class)));
        $this->app->make(ReportDefinitions::class)->add(fn (): ReportDefinition => $this->app->make(ProgramDemandReport::class));
    }
}
