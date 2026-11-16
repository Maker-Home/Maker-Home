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
 * The admin screens of claiming (docs/design.md MIG-4, W-72): the Claiming page and the page of a run of
 * invitations, in routes/web/adminClaiming.php. The menu offers the Claiming page in the People group to
 * a person who may see who has claimed their record.
 */
final class AdminClaimingServiceProvider extends ServiceProvider
{
    /** Where the Claiming page stands in the menu: after the plans and the agreements. */
    public const int POSITION = 33;

    /**
     * Add the Claiming page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Claiming', 'admin.claiming.index', self::POSITION, PermissionKey::MembersClaimView))->in(AdminMenuGroup::People));
        });
    }

    /**
     * Give the claiming pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.claiming.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
