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
 * The admin screens of mailing lists (docs/design.md MSG-3, MSG-4, MIG-25): the Mailing lists page, one
 * list with its recipients, and their forms, in routes/web/adminMailingLists.php. The menu offers the
 * Mailing lists page in the Communications group, after the notifications, to a person who may view lists.
 */
final class AdminMailingListsServiceProvider extends ServiceProvider
{
    /** Where the Mailing lists page stands in its group: after the notifications. */
    public const int POSITION = 82;

    /**
     * Add the Mailing lists page to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Mailing lists', 'admin.mailingLists.index', self::POSITION, PermissionKey::MessagesMailingListView))->in(AdminMenuGroup::Communications));
        });
    }

    /**
     * Give the mailing list pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.mailingLists.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
