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
 * The admin screens of agreements (docs/design.md AGR-1 to AGR-3, W-18): the Agreements page, its forms
 * and a version shown whole, in routes/web/adminAgreements.php. The menu offers the Agreements page in
 * the People group to a person who may manage agreements.
 */
final class AdminAgreementsServiceProvider extends ServiceProvider
{
    /** Where the Agreements page stands in the menu: after the plans. */
    public const int POSITION = 32;

    /**
     * Add the Agreements page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Agreements', 'admin.agreements.index', self::POSITION, PermissionKey::MembersAgreementManage))->in(AdminMenuGroup::People));
        });
    }

    /**
     * Give the agreement pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.agreements.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
