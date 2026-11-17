<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's API documentation page: its menu entry, after the API keys, offered to everyone signed in,
 * since the one operation behind it, readSpecification, is public (docs/design.md API-9, PRM-11). The
 * routes are routes/web/adminApiDocumentation.php, which the application loads with every route file.
 */
final class AdminApiDocumentationServiceProvider extends ServiceProvider
{
    /** Where the API documentation stands in the menu: after the API keys. */
    public const int POSITION = AdminKeysServiceProvider::POSITION + 1;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('API documentation', 'admin.apiDocumentation', self::POSITION))->in(AdminMenuGroup::Connections));
        });
    }
}
