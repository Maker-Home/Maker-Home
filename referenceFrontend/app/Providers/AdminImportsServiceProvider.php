<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin screens for imports (docs/design.md MIG-3): their menu entry, offered to a person the API
 * says may see import runs. Their routes are routes/web/adminImports.php, loaded with the others.
 */
final class AdminImportsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 88;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Imports', 'admin.imports', self::POSITION, PermissionKey::SystemImportView))->in(AdminMenuGroup::Connections));
        });
    }
}
