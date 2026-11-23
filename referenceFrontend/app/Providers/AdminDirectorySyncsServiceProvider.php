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
 * The admin screen of directory syncs (docs/design.md SLK-4): the Channels page and the form that makes
 * a channel a directory sync, in routes/web/adminDirectorySyncs.php. The menu offers the Channels page in the Communications
 * group, after the broadcasts, to a person who may view directory syncs.
 */
final class AdminDirectorySyncsServiceProvider extends ServiceProvider
{
    /** Where the Channels page stands in its group: after the broadcasts. */
    public const int POSITION = 86;

    /**
     * Add the Channels page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Channels', 'admin.directorySyncs.index', self::POSITION, PermissionKey::MessagesDirectorySyncView))->in(AdminMenuGroup::Communications));
        });
    }

    /**
     * Give the Channels pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.directorySyncs.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
