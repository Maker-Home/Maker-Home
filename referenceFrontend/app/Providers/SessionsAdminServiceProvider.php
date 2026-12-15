<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\Metric;
use App\Http\Controllers\Admin\Sessions\ManagedSessionList;
use App\Http\Controllers\Admin\Sessions\SessionChangeRequestList;
use App\Http\Controllers\Admin\Sessions\SessionFormReader;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Home\HomeNumber;
use App\Support\Admin\Home\HomeNumbers;
use App\Support\Admin\Home\HomeShortcut;
use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for sessions (docs/design.md ADM-1, W-39, W-54), in routes/web/adminSessions.php: the
 * menu entry Sessions, first in the group Events, offered to a person who may read every session, as the
 * admin's page of a session asks it (`readSessionNeighbors`), and the list registers its declaration ({@see ManagedSessionList}), so its bar is drawn
 * from it and a session's page steps through it. The home's numbers to watch show the seats filled this
 * week, leading to the list of that week's sessions. Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class SessionsAdminServiceProvider extends ServiceProvider
{
    /** Where Sessions stands in the menu: first of its group, ahead of the categories and the programs. */
    public const int POSITION = 10;

    /** Where the seats filled stand among the home's numbers to watch. */
    public const int NUMBER_POSITION = 40;

    /**
     * Bind the reads of a session's fields for the request ({@see SessionFormReader}), and add the menu entry, the list to the registered lists, today's sessions and a new session to the
     * home's shortcuts, and the seats filled this week to its numbers, leading to the sessions of the week
     * the API counted.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(SessionFormReader::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Sessions', 'admin.sessions.index', self::POSITION, 'readSessionNeighbors'))->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ManagedSessionList::declaration());
            $lists->add(SessionChangeRequestList::declaration());
        });
        $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
            $shortcuts->add(new HomeShortcut('Today\'s classes', 'admin.sessions.index', 30, 'readSessionNeighbors', 'calendar-event', static fn (string $today): array => ['from' => $today, 'until' => $today]));
            $shortcuts->add(new HomeShortcut('Add a session', 'admin.sessions.new', 40, 'createSession', 'calendar-event'));
        });
        $this->callAfterResolving(HomeNumbers::class, static function (HomeNumbers $numbers): void {
            $numbers->add(new HomeNumber(
                'seatsFilled',
                self::NUMBER_POSITION,
                ['readSessionNeighbors'],
                'seatsFilled',
                static fn (Metric $seats): string => self::seatsLine($seats),
                'admin.sessions.index',
                static fn (Metric $seats): array => array_filter(['from' => $seats->from, 'until' => $seats->until], static fn (?string $day): bool => $day !== null),
            ));
        });
    }

    /**
     * The line under the seats filled: how many seats are taken of how many are offered this week.
     *
     * @param  Metric  $seats  The metric of the seats filled.
     */
    public static function seatsLine(Metric $seats): string
    {
        if ($seats->total === null || $seats->total === 0) {
            return 'No seats this week';
        }

        return number_format($seats->value).' of '.number_format($seats->total).' seats this week';
    }

    /**
     * Give the session pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.sessions.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
