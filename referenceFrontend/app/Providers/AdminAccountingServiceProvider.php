<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Accounting\AccountingPostingList;
use App\Services\Admin\AccountingPlugin;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The books (docs/design.md PAY-15, QBO-6, W-150), in routes/web/adminAccounting.php: the page Accounting
 * postings, with Retry and Post again. It is reached from the accounting plugin's page and from a task of the
 * list Accounting postings, never from the admin menu, and the list registers its declaration (ADM-1). The accounting
 * plugin that is on, which the pages of the books name, is read once a request ({@see AccountingPlugin}).
 * Each page of the books is given what its last form left ({@see FormFaults}).
 */
final class AdminAccountingServiceProvider extends ServiceProvider
{
    /**
     * Register the page's list, and bind the accounting plugin for the request.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(AccountingPlugin::class);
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
