<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\LeavingSource;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Queues\HeldType;
use App\Services\Access\CredentialResolvers;
use App\Services\PrintedCodes\LeavingPrintedCodes;
use App\Services\PrintedCodes\PrintedCodePathResolver;
use App\Services\PrintedCodes\PrintedCodeReferenceHolder;
use App\Services\PrintedCodes\PrintedCodeResolver;
use App\Services\Queues\Facts\LeavingSources;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The printed codes part (docs/design.md ACC-4, SEC-10, MEM-14): codes an admin makes for a person, of
 * which the server keeps a fingerprint alone.
 *
 * It adds the printed code to the types of credential, so the access check finds whose a scanned code is
 * through the registry and never names this part; resolves the path parameter `printedCodeId`, which
 * names its record; and registers its holder of references to people, so a merge moves a person's codes
 * to the person kept.
 */
final class PrintedCodesServiceProvider extends ServiceProvider
{
    /**
     * Add the type of credential, the path parameter and the holder.
     */
    public function boot(): void
    {
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::PrintedCode, fn (): CredentialResolver => $this->app->make(PrintedCodeResolver::class));
        $this->app->make(PathRecords::class)->register('printedCodeId', fn (): PathRecordResolver => $this->app->make(PrintedCodePathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PrintedCodeReferenceHolder::class));
        $this->app->make(LeavingSources::class)->add(HeldType::PrintedCode, fn (): LeavingSource => $this->app->make(LeavingPrintedCodes::class));
    }
}
