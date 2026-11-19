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
 * How the instructors of a course or a class are paid, on the admins' pages of them (docs/design.md INS-3),
 * in routes/web/adminInstructorPay.php: the Instructor pay card, which the course's and the class's pages
 * draw, and its form; and the treasurer's page of instructor pay (INS-4, INS-5), with its Waiting tab and
 * Change amount. It now adds one entry to the menu: Instructor pay, in the Money group, after the
 * disputes, to a person who may read instructor pay. Each of its views is given what its last form left
 * ({@see FormFaults}).
 */
final class AdminInstructorPayServiceProvider extends ServiceProvider
{
    /** Where Instructor pay stands in the menu: in the Money group, after the disputes. */
    public const int POSITION = 35;

    /**
     * Add Instructor pay to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Instructor pay', 'admin.instructorPay.index', self::POSITION, PermissionKey::MoneyInstructorPayView))->in(AdminMenuGroup::Money));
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
