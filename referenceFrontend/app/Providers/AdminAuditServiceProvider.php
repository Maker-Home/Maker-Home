<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The audit trail screen's part of the admin screens: its menu entry, offered to a person who may read the audit trail.
 * Its route is routes/web/adminAudit.php.
 */
final class AdminAuditServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 72;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Audit trail', 'admin.audit', self::POSITION, PermissionKey::SystemAuditView))->in(AdminMenuGroup::ReportsAndRecords));
        });
    }
}
