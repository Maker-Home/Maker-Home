<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\InstructorPay\PaidList;
use App\Http\Controllers\Admin\InstructorPay\WaitingList;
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
 * How the instructors of a program or a class are paid, on the admins' pages of them (docs/design.md INS-3),
 * in routes/web/adminInstructorPay.php: the Instructor pay card, which the program's and the class's pages
 * draw, and its form; and the treasurer's page of instructor pay (INS-4, INS-5), with its Waiting tab and
 * Change amount. It adds one entry to the menu: Instructor pay, in the Events group, after Reviews, to
 * a person who may read instructor pay. Each of its views is given what its last form left
 * ({@see FormFaults}). The lists of its Waiting and Paid tabs register their declarations (ADM-1).
 */
final class AdminInstructorPayServiceProvider extends ServiceProvider
{
    /** Where Instructor pay stands in the menu: in the Events group, after Reviews. */
    public const int POSITION = 35;

    /**
     * Add Instructor pay to the menu, and register the lists of its Waiting and Paid tabs.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Instructor pay', 'admin.instructorPay.index', self::POSITION, 'listAllPersonEarnings'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(WaitingList::declaration());
            $lists->add(PaidList::declaration());
        });
    }

    /**
     * Give the card, the forms and the page what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.instructorPay.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
