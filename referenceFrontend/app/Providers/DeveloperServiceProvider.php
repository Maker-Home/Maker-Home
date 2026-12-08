<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\EnvironmentName;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

/**
 * The Developer group's two entries that belong to no admin screen (docs/design.md ADM-20, section 5.4):
 * Personal access tokens, which opens the person's own tokens on Where you are signed in, and Components,
 * the kit's component page. Both name no operation, so the account menu draws them beside API documentation
 * ({@see AdminMenu::entriesForEveryoneIn()}). Components is added only where the site serves its page, by the
 * environment's word routes/web/kit.php reads, so the entry exists exactly where its page does.
 */
final class DeveloperServiceProvider extends ServiceProvider
{
    /** The id of the card of the person's tokens on Where you are signed in, which the entry opens at. */
    public const string TOKENS_CARD = 'tokensTitle';

    /**
     * Add the menu entries.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu, Container $app): void {
            $menu->add((new AdminMenuEntry('Personal access tokens', 'portal.security', 50))->in(AdminMenuGroup::Developer)->at(self::TOKENS_CARD));
            if ($app->make(EnvironmentName::class)->servesDevelopmentPages()) {
                $menu->add((new AdminMenuEntry('Components', 'kit.components', 60))->in(AdminMenuGroup::Developer));
            }
        });
    }
}
