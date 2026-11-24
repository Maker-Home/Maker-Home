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
 * The admin screens for the organization's own profile fields (docs/design.md MEM-13): each listed, made,
 * changed and deleted, in routes/web/adminProfileFields.php. The menu offers them, in the group Set up,
 * to a person the API says may manage them, since anyone may read the fields and only they are offered
 * anything to do there. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminProfileFieldsServiceProvider extends ServiceProvider
{
    /** Where the fields stand in the menu: after Event categories, before Documents, in the group Set up. */
    public const int POSITION = 60;

    /**
     * Add the fields to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Profile fields', 'admin.profileFields.index', self::POSITION, PermissionKey::MembersProfileFieldManage))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the fields' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.profileFields.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
