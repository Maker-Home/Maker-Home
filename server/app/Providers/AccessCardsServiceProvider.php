<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\ChildrenPendingSignIn;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Access\AccessCredentialType;
use App\Enums\People\PersonInclude;
use App\Models\AccessCards\AccessCard;
use App\Services\Access\CredentialResolvers;
use App\Services\AccessCards\AccessCardClashes;
use App\Services\AccessCards\AccessCardDigestKey;
use App\Services\AccessCards\AccessCardNumbers;
use App\Services\AccessCards\AccessCardPathResolver;
use App\Services\AccessCards\AccessCardReferenceHolder;
use App\Services\AccessCards\AccessCardResolver;
use App\Services\AccessCards\AccessCards;
use App\Services\AccessCards\AccessCardsInclude;
use App\Services\AccessCards\AssignedByColumn;
use App\Services\AccessCards\NoChildAwaitsSignIn;
use App\Services\AccessCards\Reports\AccessCardUseReport;
use App\Services\AccessCards\Reports\MembersWithoutBadgeReport;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Reports\ReportDefinitions;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Support\ServiceProvider;

/**
 * The access cards part (docs/design.md ACC-6, ACC-18, D195, D273, SEC-64, MEM-14): cards assigned to
 * people, of which the server keeps each number as a digest and encrypted.
 *
 * It resolves the path parameter `accessCardId`, adds the include `accessCards` to a person's read,
 * registers the encrypted numbers and the key their digests are made under for re-encryption and its holder of references to people, so a merge
 * moves a person's cards to the person kept. Whether a child awaits their own sign-in is the people
 * part's to answer: until a binding of its own is made, nobody does. It adds the card's resolver to the
 * types of credential a reader is asked about, under {@see AccessCredentialType::AccessCard}, as the badge
 * and the session pass are added: a card is then read only at a reader whose record says it reads cards
 * (ACC-24), and its person is decided on by the one decider as for any credential. It adds the two reports
 * of how much the card is still used to the catalogue (ACC-22).
 */
final class AccessCardsServiceProvider extends ServiceProvider
{
    /**
     * The answer of no for every child, where no other part has bound one, and the digest key and whether
     * a card keeps who assigned it, each read once a process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singletonIf(ChildrenPendingSignIn::class, NoChildAwaitsSignIn::class);
        $this->app->singleton(AccessCardDigestKey::class);
        $this->app->singleton(AssignedByColumn::class);
        $this->app->singleton(AccessCardClashes::class);
        $this->app->singleton(AccessCardNumbers::class);
        $this->app->singleton(AccessCardPathResolver::class);
        $this->app->singleton(AccessCardReferenceHolder::class);
        $this->app->singleton(AccessCardResolver::class);
        $this->app->singleton(AccessCardUseReport::class);
        $this->app->singleton(AccessCards::class);
        $this->app->singleton(AccessCardsInclude::class);
        $this->app->singleton(MembersWithoutBadgeReport::class);
        $this->app->singleton(NoChildAwaitsSignIn::class);
    }

    /**
     * Add the card's resolver, the path parameter, the include, the store of numbers, the holder and the
     * reports.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(AccessCard::class);
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::AccessCard, fn (): CredentialResolver => $this->app->make(AccessCardResolver::class));
        $this->app->make(PathRecords::class)->register('accessCardId', fn (): PathRecordResolver => $this->app->make(AccessCardPathResolver::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::AccessCards, fn (): RecordInclude => $this->app->make(AccessCardsInclude::class));
        // Added once the application has booted, so the settings' store, which every other store's walk
        // follows, is ahead of it whatever order the parts boot in.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('accessCardNumbers', fn (): AccessCardNumbers => $this->app->make(AccessCardNumbers::class));
            $this->app->make(ReencryptableStores::class)->add('accessCardDigestKey', fn (): AccessCardDigestKey => $this->app->make(AccessCardDigestKey::class));
        });
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccessCardReferenceHolder::class));
        $this->app->make(ReportDefinitions::class)->add(fn (): ReportDefinition => $this->app->make(AccessCardUseReport::class));
        $this->app->make(ReportDefinitions::class)->add(fn (): ReportDefinition => $this->app->make(MembersWithoutBadgeReport::class));
    }
}
