<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\People\PersonInclude;
use App\Services\IdentityChecks\IdentityCheckPathResolver;
use App\Services\IdentityChecks\IdentityCheckReferenceHolder;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Services\IdentityChecks\IdentityDocumentNotices;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\PathRecords;
use App\Support\Files\FilePurposes;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The identity checks part (docs/design.md MEM-18, SEC-35, MEM-14): the record that a person's identity
 * document was looked at in person, at orientation, the setting of what is kept of it, and the image of
 * the document where one is kept.
 *
 * It adds the include `identityChecks` to a person's read, declares the setting with its check, registers
 * its holder of references to people, so a merge moves the checks that name a person, resolves the path
 * parameter `identityCheckId`, and declares the file purpose of an image and the notice of an opening.
 */
final class IdentityChecksServiceProvider extends ServiceProvider
{
    /**
     * Add the include, the setting, the holder, the path parameter, the file purpose and the notice.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(PersonInclude::IdentityChecks, fn (): RecordInclude => $this->app->make(PersonIdentityChecksInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (IdentityCheckSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (IdentityCheckSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(IdentityCheckReferenceHolder::class));
        $this->app->make(PathRecords::class)->register('identityCheckId', fn (): PathRecordResolver => $this->app->make(IdentityCheckPathResolver::class));
        $this->app->make(FilePurposes::class)->declare(IdentityDocumentImages::purpose());
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (IdentityDocumentNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
