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
 * The admin screens of blasts (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8): the list, a blast's page, its
 * form and the window that sends it, in routes/web/adminBlasts.php. The menu offers the Blasts page in
 * the Communications group, after the mailing lists, to a person who may read blasts.
 */
final class AdminBlastsServiceProvider extends ServiceProvider
{
    /** Where the Blasts page stands in its group: after the notifications and the mailing lists. */
    public const int POSITION = 84;

    /**
     * Add the Blasts page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Blasts', 'admin.blasts.index', self::POSITION, PermissionKey::MessagesBlastView))->in(AdminMenuGroup::Communications));
        });
    }

    /**
     * Give the blast screens what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.blasts.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
