<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\Metric;
use App\Http\Controllers\Admin\People\PeopleList;
use App\Http\Controllers\Admin\People\PersonAccessReader;
use App\Http\Controllers\Admin\People\PersonActivityReader;
use App\Http\Controllers\Admin\People\PersonDetailsReader;
use App\Http\Controllers\Admin\People\PersonMessagesList;
use App\Http\Controllers\Admin\People\PersonMessagesReader;
use App\Http\Controllers\Admin\People\PersonOverviewReader;
use App\Http\Controllers\Admin\People\PersonPageRecord;
use App\Http\Controllers\Admin\People\PersonRegistrationsReader;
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
 * The admin screens' people (docs/design.md ADM-1, ADM-2, MEM-10, MEM-14): the list of people, a new
 * person, a person's page with its forms, and merging two records, in routes/web/adminPeople.php. The
 * menu offers the list to a person who may list people, and the list registers its declaration
 * ({@see PeopleList}), so its bar is drawn from it and a person's page steps through it, as the list of a
 * person's messages on their page does ({@see PersonMessagesList}). Each page is given
 * what its last form left ({@see FormFaults}).
 */
final class PeopleAdminServiceProvider extends ServiceProvider
{
    /** Where the list of people stands in the menu. */
    public const int MENU_POSITION = 20;

    /**
     * Add the list of people to the menu and to the registered lists, finding and adding a person to the
     * home's shortcuts, and the members in good standing to its numbers, with those in their grace period
     * under them.
     */
    #[\Override]
    public function register(): void
    {
        // The readers of a person's page are bound for the request, so each round reads what the one before asked.
        $this->app->scoped(PersonPageRecord::class);
        $this->app->scoped(PersonDetailsReader::class);
        $this->app->scoped(PersonOverviewReader::class);
        $this->app->scoped(PersonAccessReader::class);
        $this->app->scoped(PersonRegistrationsReader::class);
        $this->app->scoped(PersonMessagesReader::class);
        $this->app->scoped(PersonActivityReader::class);
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('People', 'admin.people.index', 5, 'listPeople'))->in(AdminMenuGroup::Alone));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(PeopleList::declaration());
            $lists->add(PersonMessagesList::declaration());
        });
        $this->callAfterResolving(HomeShortcuts::class, static function (HomeShortcuts $shortcuts): void {
            $shortcuts->add(new HomeShortcut('Find a person', 'admin.people.index', 10, 'listPeople', 'search'));
            $shortcuts->add(new HomeShortcut('Add a person', 'admin.people.create', 20, 'createPerson', 'user'));
        });
        $this->callAfterResolving(HomeNumbers::class, static function (HomeNumbers $numbers): void {
            $numbers->add(new HomeNumber(
                'membersInGoodStanding',
                10,
                ['listMemberships'],
                'membersInGrace',
                static fn (Metric $grace): string => self::inGrace($grace),
                'admin.people.index',
                static fn (Metric $metric): array => ['standing' => 'good'],
            ));
        });
    }

    /**
     * The line under the members in good standing: how many more are in their grace period.
     *
     * @param  Metric  $grace  The metric of the people in their grace period.
     */
    public static function inGrace(Metric $grace): string
    {
        return match (true) {
            $grace->value === 0 && ! $grace->valueIsMore => 'No one is in their grace period',
            $grace->value === 1 && ! $grace->valueIsMore => '1 more is in their grace period',
            default => ($grace->valueIsMore ? 'More than ' : '').number_format($grace->value).' more are in their grace period',
        };
    }

    /**
     * Give the people pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.people.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
