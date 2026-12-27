<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Tools\ToolInclude;
use App\Models\Areas\Area;
use App\Models\Areas\AreaAgeLine;
use App\Models\Areas\AreaCertification;
use App\Models\Areas\AreaHoursPeriod;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolAgeLine;
use App\Models\Tools\ToolCertification;
use App\Services\Areas\AreaAccessHours;
use App\Services\Areas\AreaHours;
use App\Services\Areas\AreaList;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Areas\RetireContents;
use App\Services\Areas\RetireMoves;
use App\Services\Areas\RetireUseMoves;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Places\AreaRetirementPreviews;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlacePathResolver;
use App\Services\Places\PlaceRecordResource;
use App\Services\Places\PlaceReferenceHolder;
use App\Services\Places\PlaceResources;
use App\Services\Tools\ToolList;
use App\Services\Tools\ToolRequirementsInclude;
use App\Services\Tools\Tools;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\GrantLimitRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The tools and areas part (ACC-29, ACC-12): the places that access is controlled to, with the
 * out-of-service mark of a tool or an area.
 *
 * Areas nest, and a tool belongs to an area or to none. A holding may be limited to an area. The marks
 * hold the references to people a merge moves.
 */
final class PlacesServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(Tools::class);
        $this->app->singleton(Areas::class);
        $this->app->singleton(NamedPlaces::class);
        $this->app->singleton(PlaceResources::class);
        $this->app->singleton(PlaceReferenceHolder::class);
        $this->app->singleton(AreaAccessHours::class);
        $this->app->singleton(AreaHours::class);
        $this->app->singleton(AreaList::class);
        $this->app->singleton(AreaRequirements::class);
        $this->app->singleton(RetireContents::class);
        $this->app->singleton(RetireMoves::class);
        $this->app->singleton(RetireUseMoves::class);
        $this->app->singleton(ToolList::class);
        $this->app->singleton(ToolRequirementsInclude::class);
        $this->app->singleton(AreaRetirementPreviews::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(AreaAgeLine::class, AreaCertification::class, AreaHoursPeriod::class, ToolAgeLine::class, ToolCertification::class);
        $this->app->make(AuditRecordNames::class)->add(Area::class, Tool::class);
        $paths = $this->app->make(PathRecords::class);
        foreach ([PlaceRecordResource::TOOL, PlaceRecordResource::AREA] as $parameter) {
            $paths->register($parameter, fn (): PathRecordResolver => $this->app->make(PlacePathResolver::class, ['parameter' => $parameter]));
            $paths->registerResource($parameter, fn (): PathRecordResource => $this->app->make(PlaceRecordResource::class, ['parameter' => $parameter]));
        }
        $this->app->make(GrantLimitRecords::class)->add(HoldingLimitType::Area, fn (string $id): bool => $this->app->make(Areas::class)->record($id) !== null);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PlaceReferenceHolder::class));
        $this->app->make(RecordIncludes::class)->add(ToolInclude::Requirements, fn (): RecordInclude => $this->app->make(ToolRequirementsInclude::class));
    }
}
