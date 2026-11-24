<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\BillerSwitchList;
use App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches;
use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeList;
use App\Http\Controllers\Admin\BillingSwitch\StorageAtTheStoreList;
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
 * The admin's screens for the switch of billing from the source to this system (docs/design.md MIG-14 to
 * MIG-17, MIG-28), in routes/web/adminBillingSwitch.php. The menu offers Billing switch, then Shadow
 * billing, among the money screens to a person who may view the switch, and the three lists register their
 * declarations ({@see BillerSwitchList}, {@see ShadowChargeList}, {@see StorageAtTheStoreList}), so their
 * bars are drawn from them. The
 * pages are given what their last form left.
 */
final class AdminBillingSwitchServiceProvider extends ServiceProvider
{
    /** Where Billing switch stands in the menu: after Billing, before Shadow billing. */
    public const int POSITION = 45;

    /** Where Shadow billing stands in the menu, after Billing switch. */
    public const int SHADOW_POSITION = 50;

    /**
     * Add Billing switch and Shadow billing to the menu, and their lists to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(ListBillerSwitches::TITLE, BillerSwitchList::ROUTE, self::POSITION, PermissionKey::MoneyBillerSwitchView))->in(AdminMenuGroup::Money));
            $menu->add((new AdminMenuEntry(ListShadowCharges::TITLE, 'admin.billingSwitch.shadowBilling', self::SHADOW_POSITION, PermissionKey::MoneyBillerSwitchView))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(BillerSwitchList::declaration());
            $lists->add(ShadowChargeList::declaration());
            $lists->add(StorageAtTheStoreList::declaration());
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.billingSwitch.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
