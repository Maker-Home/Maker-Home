<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's list of referrals (docs/design.md REF-1 to REF-4), in routes/web/adminReferrals.php. The
 * menu offers Referrals in the Money group, after instructor pay, to a person who may list every membership,
 * and draws it disabled for anyone else. A person's page leads to it, kept to the referrals they made.
 */
final class AdminReferralsServiceProvider extends ServiceProvider
{
    /** Where the referrals stand in the menu: in the Money group, after instructor pay and before billing. */
    public const int POSITION = 38;

    /**
     * Add the referrals to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Referrals', 'admin.referrals', self::POSITION, PermissionKey::MembersMembershipList))->in(AdminMenuGroup::Money));
        });
    }
}
