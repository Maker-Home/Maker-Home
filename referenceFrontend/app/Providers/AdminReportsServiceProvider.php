<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The Reports screens' part of the admin screens (docs/design.md REP-4): the menu entry, first under
 * Reports and records and offered to a person who may run reports, and what the last form left for the
 * pages. Its routes are routes/web/adminReports.php; the schedules stand under the same entry.
 */
final class AdminReportsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu: ahead of the audit trail in its group. */
    public const int POSITION = AdminAuditServiceProvider::POSITION - 1;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Reports', 'admin.reports.index', self::POSITION, PermissionKey::ReportsReportRun))->in(AdminMenuGroup::ReportsAndRecords));
        });
    }

    /**
     * Give the report pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.reports.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
