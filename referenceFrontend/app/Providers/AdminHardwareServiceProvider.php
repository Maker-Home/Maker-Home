<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Hardware\HardwareList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Home\HomeShortcut;
use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screen of the hardware: its menu entry in the Ops Settings group, after the documents, offered to a person the API says
 * may view the hardware (docs/design.md D38), the list of hardware's declaration ({@see HardwareList}), so a
 * piece's page steps through it, and the admin home's shortcut Unlock, which opens the Unlock form in a modal (HW-16). The routes are routes/web/adminHardware.php, which the
 * application loads with every route file.
 */
final class AdminHardwareServiceProvider extends ServiceProvider
{
    /** Where the hardware stands in its group: after the documents and before the roles. */
    public const int POSITION = 80;

    /**
     * Add the menu entry, and the list of hardware to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Hardware', 'admin.hardware.index', self::POSITION, 'listHardware'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(HardwareList::declaration());
        });
        $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
            $shortcuts->add(new HomeShortcut('Unlock', 'admin.hardware.unlockForm', 50, 'unlockHardware', 'hourglass', modal: true));
        });
    }

    /**
     * Give the Hardware page, a new piece's page and a piece's page what a refused press left, and the forms of Update, of Update
     * all and of a release their own refusal.
     */
    public function boot(): void
    {
        View::composer(['admin.hardware.index', 'admin.hardware.new', 'admin.hardware.show', 'admin.hardware.unlock', 'admin.hardware.update', 'admin.hardware.updateAll', 'admin.hardware.uploadRelease'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
