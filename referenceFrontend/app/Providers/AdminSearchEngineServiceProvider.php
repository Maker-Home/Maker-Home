<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The search screen's part of the admin screens: its menu entry, offered to a person who may see how
 * search stands. Its routes are routes/web/adminSearchEngine.php.
 */
final class AdminSearchEngineServiceProvider extends ServiceProvider
{
    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Search', 'admin.searchEngine', 'readSearchState'))->in(AdminMenuGroup::System));
        });
    }
}
