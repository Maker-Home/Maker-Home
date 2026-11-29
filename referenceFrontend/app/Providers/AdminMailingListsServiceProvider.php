<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\MailingLists\MailingListList;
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
 * The admin screens of mailing lists (docs/design.md MSG-3, MSG-4, MIG-25): the Mailing lists page, one
 * list's page, which is its form, with its recipients, and New mailing list, in
 * routes/web/adminMailingLists.php. The menu offers the Mailing lists page in the Communications group, after
 * the notifications, to a person who may view lists, and the list registers its declaration, which a list's
 * page steps through ({@see MailingListList}).
 */
final class AdminMailingListsServiceProvider extends ServiceProvider
{
    /** Where the Mailing lists page stands in its group: after the notifications. */
    public const int POSITION = 82;

    /**
     * Add the Mailing lists page to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Mailing lists', 'admin.mailingLists.index', self::POSITION, 'readMailingList'))->in(AdminMenuGroup::Communications));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(MailingListList::declaration());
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
