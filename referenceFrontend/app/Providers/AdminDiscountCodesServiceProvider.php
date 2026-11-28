<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeClaimList;
use App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeList;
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
 * The admin's discount codes (docs/design.md PAY-17), in routes/web/adminDiscountCodes.php: the list,
 * a code's page, which is its form, with its claims, a claim released, a new code's page, and a code saved
 * or ended. The menu offers Discount codes in the Money group, after the upcoming renewals, to a person who
 * may view them. The list of codes registers its declaration ({@see DiscountCodeList}), so a code's page
 * steps through it, and a code's claims theirs ({@see DiscountCodeClaimList}), so its bar is drawn from it.
 * Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminDiscountCodesServiceProvider extends ServiceProvider
{
    /** Where the discount codes stand in the menu: in the Money group, after the upcoming renewals. */
    public const int POSITION = 50;

    /**
     * Add the discount codes to the menu, and a code's claims to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Discount codes', 'admin.discountCodes.index', 30, 'listDiscountCodes'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(DiscountCodeList::declaration());
            $lists->add(DiscountCodeClaimList::declaration());
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.discountCodes.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
