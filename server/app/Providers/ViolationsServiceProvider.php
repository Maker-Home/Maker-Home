<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Violations\ReadViolation;
use App\Http\Controllers\Api\Violations\ReadViolationType;
use App\Http\Resources\Violations\Violation as ViolationResource;
use App\Http\Resources\Violations\ViolationType as ViolationTypeResource;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\Violations\ViolationsReport;
use App\Services\Violations\PersonViolationsInclude;
use App\Services\Violations\ViolationActivitySource;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\ViolationFilePathResolver;
use App\Services\Violations\ViolationFiles;
use App\Services\Violations\ViolationNotices;
use App\Services\Violations\ViolationOwnRecord;
use App\Services\Violations\ViolationPathResolver;
use App\Services\Violations\ViolationReferenceHolder;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationsTaskList;
use App\Services\Violations\ViolationTypePathResolver;
use App\Services\Violations\ViolationTypes;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Files\FilePurposes;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Violations\ViolationSettings;
use Illuminate\Support\ServiceProvider;

/**
 * The violations part (VIO-1 to VIO-12): the violation types and the violations recorded on
 * people, their path parameters, their files, the two thresholds, the board's task list Violations to review,
 * the notices to the person, the person's activity, the report, and the merge of a person's violations.
 */
final class ViolationsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonViolationsInclude::class);
        $this->app->singleton(ViolationActivitySource::class);
        $this->app->singleton(ViolationResources::class);
        $this->app->singleton(ViolationFilePathResolver::class);
        $this->app->singleton(ViolationFiles::class);
        $this->app->singleton(ViolationNotices::class);
        $this->app->singleton(ViolationOwnRecord::class);
        $this->app->singleton(ViolationPathResolver::class);
        $this->app->singleton(ViolationAuthorization::class);
        $this->app->singleton(ViolationReferenceHolder::class);
        $this->app->singleton(ViolationTypePathResolver::class);
        $this->app->singleton(ViolationTypes::class);
        $this->app->singleton(Violations::class);
        $this->app->singleton(ViolationsTaskList::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A violation is named by its person and its type, never what happened.
        $recordNames->addNamedBy(Violation::class, $recordNames->joining(Violation::class, 'person_id', ': ', 'violation_type_id'));
        $this->app->make(AuditRecordNames::class)->add(ViolationType::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('violationTypeId', fn (): PathRecordResolver => $this->app->make(ViolationTypePathResolver::class));
        $paths->register('violationId', fn (): PathRecordResolver => $this->app->make(ViolationPathResolver::class));
        $paths->register('violationFileId', fn (): PathRecordResolver => $this->app->make(ViolationFilePathResolver::class));
        $paths->registerResource('violationTypeId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'violationTypeId', ViolationType::class, ReadViolationType::class, static fn (ViolationType $type): ViolationTypeResource => ViolationTypeResource::of($type)));
        $paths->registerResource('violationId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'violationId', Violation::class, ReadViolation::class, fn (Violation $violation): ViolationResource => $this->app->make(ViolationResources::class)->one($violation)));
        $this->app->make(FilePurposes::class)->declare(ViolationFiles::purpose());
        $this->app->make(PersonFieldRecords::class)->add(Violation::class);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ViolationReferenceHolder::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Violation, fn (): ActivitySource => $this->app->make(ViolationActivitySource::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::ViolationsToReview, 'Violations to review', [TaskListKey::ViolationsToReview->startingRole()], fn (): TaskListReader => $this->app->make(ViolationsTaskList::class)));
        $this->app->make(ReportDefinitions::class)->add(fn (): ReportDefinition => $this->app->make(ViolationsReport::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ViolationNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ViolationSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Reports);
        }
        // Each threshold is checked against the other as stored, under one lock both writers take first.
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(ViolationSettings::SUSPEND_AT_POINTS, fn (string|int|bool|array $value): ?string => ViolationSettings::suspendProblem($value, fn (): int => $this->app->make(SettingsReader::class)->storedInteger(ViolationSettings::END_AT_POINTS)));
        $checks->add(ViolationSettings::END_AT_POINTS, fn (string|int|bool|array $value): ?string => ViolationSettings::endProblem($value, fn (): int => $this->app->make(SettingsReader::class)->storedInteger(ViolationSettings::SUSPEND_AT_POINTS)));
        $checks->lockFirst(ViolationSettings::SUSPEND_AT_POINTS, ViolationSettings::THRESHOLDS_LOCK);
        $checks->lockFirst(ViolationSettings::END_AT_POINTS, ViolationSettings::THRESHOLDS_LOCK);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Violations, fn (): RecordInclude => $this->app->make(PersonViolationsInclude::class));
    }
}
