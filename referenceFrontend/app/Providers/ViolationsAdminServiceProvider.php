<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Violations\ViolationList;
use App\Http\Controllers\Admin\Violations\ViolationTypeList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens of violations (docs/design.md VIO-10), in routes/web/adminViolations.php. The menu offers
 * Violations in the group Reports, after the audit trail, enabled where listViolations answers, and Violation types beside Affiliations in
 * the group Set up, enabled where listViolationTypes answers. Both lists register their declarations
 * ({@see ViolationList}, {@see ViolationTypeList}). Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class ViolationsAdminServiceProvider extends ServiceProvider
{
    /** Where Violations stands in the group Reports: after the audit trail. */
    public const int POSITION = 30;

    /** Where Violation types stands in the group Set up: right after Affiliations. */
    public const int TYPES_POSITION = 62;

    /**
     * Add the two entries to the menu, and register the two lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Violations', ViolationList::ROUTE, self::POSITION, ViolationList::OPERATION))->in(AdminMenuGroup::ReportsAndRecords));
            $menu->add((new AdminMenuEntry('Violation types', ViolationTypeList::ROUTE, self::TYPES_POSITION, ViolationTypeList::OPERATION))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ViolationList::declaration());
            $lists->add(ViolationTypeList::declaration());
        });
    }

    /**
     * Give the pages of violations what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.violations.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
