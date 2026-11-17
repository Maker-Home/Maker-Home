<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\ListShadowCharges;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's screens for the switch of billing from the source to this system (docs/design.md MIG-14 to
 * MIG-17), in routes/web/adminBillingSwitch.php. The menu offers Shadow billing in the Billing switch
 * group to a person who may view the switch.
 */
final class AdminBillingSwitchServiceProvider extends ServiceProvider
{
    /** Where Shadow billing stands in the menu: in the Billing switch group, with room before it. */
    public const int POSITION = 20;

    /**
     * Add Shadow billing to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(ListShadowCharges::TITLE, 'admin.billingSwitch.shadowBilling', self::POSITION, PermissionKey::MoneySwitchView))->in(AdminMenuGroup::BillingSwitch));
        });
    }
}
