<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * How the instructors of a course or a class are paid, on the admins' pages of them (docs/design.md INS-3),
 * in routes/web/adminInstructorPay.php: the Instructor pay card, which the course's and the class's pages
 * draw, and its form. It adds no entry to the menu. Each of its views is given what its last form left
 * ({@see FormFaults}).
 */
final class AdminInstructorPayServiceProvider extends ServiceProvider
{
    /**
     * Give the card and the form what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.instructorPay.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
