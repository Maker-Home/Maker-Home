<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\HoldingLimitKind;
use App\Services\Areas\Areas;
use App\Services\Shops\PlacePathResolver;
use App\Services\Shops\PlaceReferenceHolder;
use App\Services\Shops\Shops;
use App\Services\Tools\Tools;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\HoldingLimitRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The shops, tools and areas part (docs/design.md ACC-29, ACC-12, D109, D126): the records that access is
 * controlled to and the shops that group them, with the out-of-service mark of a tool or an area.
 *
 * It resolves the path parameters `shopId`, `toolId` and `areaId`; answers which records a holding may
 * be limited to as a shop; and holds the marks' references to people for a merge. Its operations are in
 * `routes/api/shops.php`, `routes/api/tools.php` and `routes/api/areas.php`.
 */
final class ShopsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(Shops::class);
        $this->app->singleton(Tools::class);
        $this->app->singleton(Areas::class);
    }

    /**
     * Add the path parameters, the limit's records and the holder.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        foreach (['shopId', 'toolId', 'areaId'] as $parameter) {
            $paths->register($parameter, fn (): PathRecordResolver => $this->app->make(PlacePathResolver::class, ['parameter' => $parameter]));
        }
        $this->app->make(HoldingLimitRecords::class)->add(HoldingLimitKind::Shop, fn (string $id): bool => $this->app->make(Shops::class)->record($id) !== null);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PlaceReferenceHolder::class));
    }
}
