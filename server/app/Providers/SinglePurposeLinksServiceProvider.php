<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SignInSessionType;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\LinkReferenceHolder;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Services\SignIn\TokenScopeSubjectResolver;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubjects;
use App\Support\SignIn\SessionTypeRule;
use App\Support\SignIn\SignInSessionTypes;
use App\Support\SignIn\SignInSettings;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * The sign-in part's single-purpose links (docs/design.md SEC-32, API-19, API-24, R56): it fulfils the
 * contracts `SinglePurposeLinks` and `ScopeSubjectResolver`, binds the registry of the types of sign-in session with
 * the rules of its own three types and the registry of the records links are for, declares the links'
 * settings, and registers the links' references to people for a merge. The operation that exchanges a
 * link is in `routes/api/links.php`.
 */
final class SinglePurposeLinksServiceProvider extends ServiceProvider
{
    /**
     * Bind the registries and the two contracts this part fulfils.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SignInSessionTypes::class, fn (): SignInSessionTypes => $this->signInTypes());
        $this->app->singleton(LinkSubjects::class);
        $this->app->singleton(SinglePurposeLinkService::class);
        $this->app->singleton(SinglePurposeLinkRepository::class, SinglePurposeLinkService::class);
        $this->app->singleton(ScopeSubjectResolver::class, TokenScopeSubjectResolver::class);
    }

    /**
     * Declare the settings and register the references to people.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SinglePurposeLinkSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (SinglePurposeLinkSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LinkReferenceHolder::class));
    }

    /**
     * The registry with the sign-in part's own types: a browser's session, which lives while it is used
     * and up to its greatest age and carries everything; a personal token's, which lives to its end and
     * carries what its person chose for it as it was made, everything where nothing was narrowed, since it is
     * an extension of its person's own sign-in (API-18); and a link's, which lives to its end and while it is used, carries its link's
     * type's scope, was issued for its link's record, and lives only while its link still works, so its
     * tokens stop the moment the link would be refused at an exchange.
     */
    private function signInTypes(): SignInSessionTypes
    {
        $types = new SignInSessionTypes;
        $types->add(SignInSessionType::Browser, new SessionTypeRule(
            CredentialType::Token,
            static fn (SignInSession $session): array => [TokenScope::Everything],
            SignInSettings::IDLE_SECONDS,
            SignInSettings::GREATEST_AGE_SECONDS,
            true,
        ));
        $types->add(SignInSessionType::PersonalToken, new SessionTypeRule(
            CredentialType::PersonalToken,
            static fn (SignInSession $session): array => $session->chosenScopes(),
            null,
            null,
            false,
        ));
        $types->add(SignInSessionType::Link, new SessionTypeRule(
            CredentialType::Link,
            fn (SignInSession $session): array => ($link = $this->app->make(SinglePurposeLinkService::class)->linkOf($session)) === null ? [] : [$link->type->scope()],
            SinglePurposeLinkSettings::IDLE_SECONDS,
            null,
            false,
            fn (SignInSession $session): ?Model => $this->app->make(SinglePurposeLinkService::class)->subjectOf($session),
            fn (SignInSession $session): bool => $this->app->make(SinglePurposeLinkService::class)->stillWorks($session),
        ));

        return $types;
    }
}
