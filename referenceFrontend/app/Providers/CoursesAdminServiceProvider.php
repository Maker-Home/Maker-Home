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
 * The admin screens for courses (docs/design.md EVT-1, AGE-4, ADM-1): the courses listed, made, read,
 * changed, with who can come, and retired, in routes/web/adminCourses.php. Courses is a group of the menu
 * of its own, right after Events: every course, offered to a person the API says may see courses, whose
 * pages, a course's own and its editing, stand under it; and adding one, offered to a person who may
 * manage courses. Each page is given what its last form left ({@see FormFaults}).
 */
final class CoursesAdminServiceProvider extends ServiceProvider
{
    /** Where Courses stands in the Events group: after the events and their categories. */
    public const int POSITION = 42;

    /**
     * Add Courses to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Courses', 'admin.courses.index', self::POSITION, PermissionKey::EventsCourseView))->in(AdminMenuGroup::Events));
        });
    }

    /**
     * Give the course pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.courses.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
