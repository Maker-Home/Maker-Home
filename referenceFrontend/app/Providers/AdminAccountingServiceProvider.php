<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Accounting\AccountingPostingList;
use App\Services\Admin\AccountingPlugin;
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
 * The books (docs/design.md PAY-15, QBO-6, W-150), in routes/web/adminAccounting.php: the page Accounting
 * postings, with Retry and Post again. The menu offers it in the Money group, before the payment settings,
 * to a person who may list the postings, and the list registers its declaration (ADM-1). The accounting
 * plugin that is on, which the pages of the books name, is read once a request ({@see AccountingPlugin}).
 * Each page of the books is given what its last form left ({@see FormFaults}).
 */
final class AdminAccountingServiceProvider extends ServiceProvider
{
    /** Where the page stands in the menu: in the Money group, before the payment settings. */
    public const int POSITION = AdminPaymentSettingsServiceProvider::POSITION - 2;

    /**
     * Add the page to the menu, register its list, and bind the accounting plugin for the request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(AccountingPlugin::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Accounting postings', AccountingPostingList::ROUTE, self::POSITION, AccountingPostingList::OPERATION))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(AccountingPostingList::declaration());
        });
    }

    /**
     * Give the books' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.accounting.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
