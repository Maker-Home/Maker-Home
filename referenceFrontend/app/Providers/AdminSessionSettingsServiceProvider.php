<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's Session settings page (docs/design.md ADM-21), in routes/web/adminSessionSettings.php. The menu
 * offers it last in the sessions group, to a person who may read settings. The page is given what its last
 * form left ({@see FormFaults}).
 */
final class AdminSessionSettingsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the sessions group: last, after the session reviews. */
    public const int POSITION = 90;

    /**
     * Add the entry to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(ShowSessionSettings::TITLE, 'admin.sessionSettings.index', self::POSITION, 'readSetting'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
    }

    /**
     * Give the page what its last form left.
     */
    public function boot(): void
    {
        View::composer('admin.sessions.sessionSettings.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
