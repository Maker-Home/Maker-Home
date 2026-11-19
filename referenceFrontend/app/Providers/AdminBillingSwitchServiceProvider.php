<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's screens for the switch of billing from the source to this system (docs/design.md MIG-14 to
 * MIG-17), in routes/web/adminBillingSwitch.php. The menu offers Shadow billing in the Billing switch
 * group to a person who may view the switch, and the list registers its declaration
 * ({@see ShadowChargeList}), so its bar is drawn from it.
 */
final class AdminBillingSwitchServiceProvider extends ServiceProvider
{
    /** Where Shadow billing stands in the menu: in the Billing switch group, with room before it. */
    public const int POSITION = 20;

    /**
     * Add Shadow billing to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(ListShadowCharges::TITLE, 'admin.billingSwitch.shadowBilling', 50, PermissionKey::MoneySwitchView))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ShadowChargeList::declaration());
        });
    }
}
