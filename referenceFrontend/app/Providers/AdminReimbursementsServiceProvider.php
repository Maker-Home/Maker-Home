<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Reimbursements\ReimbursementLists;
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
 * The treasurer's page Reimbursements (docs/design.md PAY-76 to PAY-78), in routes/web/adminReimbursements.php:
 * its Waiting, To pay and All tabs, and a request's Approve, Decline and Void. It adds one entry to the menu:
 * Reimbursements, in the Money group, after Instructor pay, to a person who may read reimbursement requests. Each
 * of its views is given what its last form left ({@see FormFaults}). The lists of its Waiting and All tabs register
 * their declarations (ADM-1).
 */
final class AdminReimbursementsServiceProvider extends ServiceProvider
{
    /** Where Reimbursements stands in the menu: in the Money group, after Instructor pay. */
    public const int POSITION = AdminInstructorPayServiceProvider::POSITION + 1;

    /**
     * Add Reimbursements to the menu, and register the lists of its Waiting and All tabs.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Reimbursements', 'admin.reimbursements.index', self::POSITION, ReimbursementLists::OPERATION))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ReimbursementLists::waiting());
            $lists->add(ReimbursementLists::all());
        });
    }

    /**
     * Give the page and the forms what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.reimbursements.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
