<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Resources\Hardware\Hardware as HardwareAnswer;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\CredentialTypesColumn;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwarePathResolver;
use App\Services\Hardware\HardwareReferenceHolder;
use App\Services\Hardware\HardwareService;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The hardware part (docs/design.md D38, R586, MEM-14): what the organization attaches or places, each
 * piece of a type, given its key when it hands in a set-up code.
 *
 * It binds the part's services; resolves the path parameter `hardwareId`, which names its record; and
 * registers its holder of references to people, so a merge moves who added a piece and who set it up to
 * the person kept.
 */
final class HardwareServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and whether a piece keeps what it reads, asked once a process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(HardwareService::class);
        $this->app->singleton(HardwareAnswers::class);
        $this->app->singleton(CredentialTypesColumn::class);
    }

    /**
     * Add the path parameter with its record's answer, and the holder.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        $paths->register('hardwareId', fn (): PathRecordResolver => $this->app->make(HardwarePathResolver::class));
        $paths->registerAnswer('hardwareId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'hardwareId', Hardware::class, ReadHardware::class, fn (Hardware $hardware, Caller $caller): HardwareAnswer => $this->app->make(HardwareAnswers::class)->one($hardware, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(HardwareReferenceHolder::class));
    }
}
