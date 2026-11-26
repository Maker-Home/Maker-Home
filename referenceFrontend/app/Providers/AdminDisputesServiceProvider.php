<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Money\Disputes\DisputeList;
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
 * The admin's disputes (docs/design.md PAY-11, W-16, QUE-3), in
 * routes/web/adminDisputes.php: the list and one dispute with its notes. The queue of disputes leads to
 * a dispute's page. The menu offers the disputes, in the Money group, after the payments,
 * to a person who may list them, and the list registers its declaration (ADM-1). Each page is given
 * what its last form left ({@see FormFaults}).
 */
final class AdminDisputesServiceProvider extends ServiceProvider
{
    /** Where the disputes stand in the menu: in the Money group, after the payments. */
    public const int POSITION = 30;

    /**
     * Add the disputes to the menu, and register their list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Disputes', 'admin.disputes.index', 30, 'listDisputes'))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(DisputeList::declaration());
        });
    }

    /**
     * Give the disputes' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.disputes.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
