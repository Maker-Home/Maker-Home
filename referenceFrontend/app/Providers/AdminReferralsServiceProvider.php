<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Referrals\ReferralsList;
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
 * The admin's list of referrals (docs/design.md REF-1 to REF-4), in routes/web/adminReferrals.php. The
 * menu offers Referrals in the Money group, after instructor pay, to a person who may list every membership,
 * and draws it disabled for anyone else. A person's page leads to it, kept to the referrals they made.
 * The list registers its declaration (docs/design.md ADM-1). The form of the referral program is given what
 * its last sending left.
 */
final class AdminReferralsServiceProvider extends ServiceProvider
{
    /** Where the referrals stand in the menu: in the Money group, after instructor pay and before billing. */
    public const int POSITION = 38;

    /**
     * Add the referrals to the menu, and register their list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Referrals', 'admin.referrals', self::POSITION, 'listReferrals'))->in(AdminMenuGroup::Money));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ReferralsList::declaration());
        });
    }

    /**
     * Give the referral program's form what its last sending left.
     */
    public function boot(): void
    {
        View::composer(['admin.referrals.program'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
