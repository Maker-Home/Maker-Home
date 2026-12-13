<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\Metric;
use App\Http\Controllers\Admin\Events\EventChangeRequestList;
use App\Http\Controllers\Admin\Events\EventFormReader;
use App\Http\Controllers\Admin\Events\EventList;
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
 * The admin screens for events (docs/design.md ADM-1, W-39, W-54), in routes/web/adminEvents.php: the
 * menu entry Events, first in the group Events, offered to a person who may read every event, as the
 * admin's page of an event asks it (`readEventNeighbors`), and the list registers its declaration ({@see EventList}), so its bar is drawn
 * from it and an event's page steps through it. The home's numbers to watch show the seats filled this
 * week, leading to the list of that week's events. Each page is given what its last form left
 * ({@see FormFaults}).
 */
final class EventsAdminServiceProvider extends ServiceProvider
{
    /** Where Events stands in the menu: first of its group, ahead of the areas, categories and courses. */
    public const int POSITION = 1;

    /** Where the seats filled stand among the home's numbers to watch. */
    public const int NUMBER_POSITION = 40;

    /**
     * Bind the reads of an event's fields for the request ({@see EventFormReader}), and add the menu entry, the list to the registered lists, today's events and a new event to the
     * home's shortcuts, and the seats filled this week to its numbers, leading to the events of the week
     * the API counted.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->scoped(EventFormReader::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Events/Classes', 'admin.events.index', 10, 'readEventNeighbors'))->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(EventList::declaration());
            $lists->add(EventChangeRequestList::declaration());
        });
        $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
            $shortcuts->add(new HomeShortcut('Today\'s classes', 'admin.events.index', 30, 'readEventNeighbors', 'calendar-event', static fn (string $today): array => ['from' => $today, 'until' => $today]));
            $shortcuts->add(new HomeShortcut('Add an event', 'admin.events.new', 40, 'createEvent', 'calendar-event'));
        });
        $this->callAfterResolving(HomeNumbers::class, static function (HomeNumbers $numbers): void {
            $numbers->add(new HomeNumber(
                'seatsFilled',
                self::NUMBER_POSITION,
                ['readEventNeighbors'],
                'seatsFilled',
                static fn (Metric $seats): string => self::seatsLine($seats),
                'admin.events.index',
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
     * Give the event pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.events.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
