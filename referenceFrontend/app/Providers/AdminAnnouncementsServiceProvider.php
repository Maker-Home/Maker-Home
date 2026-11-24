<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Announcements\AnnouncementList;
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
 * The admin screens of announcements (docs/design.md MSG-12): the list, an announcement's page, the form
 * of a new one with its confirm, and the form that changes one, in routes/web/adminAnnouncements.php. The
 * menu offers the Announcements page in the Communications group, after Broadcasts, to every admin, since
 * its read, listAnnouncements, answers the current announcements to anyone; what only a reader of every
 * broadcast is shown (another status, where one went) is drawn disabled; the list registers its declaration
 * ({@see AnnouncementList}).
 */
final class AdminAnnouncementsServiceProvider extends ServiceProvider
{
    /** Where the Announcements page stands in its group: after Broadcasts, before Channels. */
    public const int POSITION = 85;

    /**
     * Add the Announcements page to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Announcements', AnnouncementList::ROUTE, self::POSITION, 'listAnnouncements'))->in(AdminMenuGroup::Communications));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(AnnouncementList::declaration());
        });
    }

    /**
     * Give the announcement screens what their last form left. The announcement's fields drawn inside
     * another page's form (admin.announcements.fields) keep that page's, where it gives them.
     */
    public function boot(): void
    {
        View::composer('admin.announcements.*', static function (BladeView $view): void {
            if (! array_key_exists('faults', $view->getData())) {
                $view->with('faults', FormFaults::fromSession(app(Session::class)));
            }
        });
    }
}
