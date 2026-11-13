<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens' queues (docs/design.md QUE-2): a queue's items and their forms, in
 * routes/web/adminQueues.php. They have no menu entry: a queue is opened from the admin home, which
 * lists the person's queues. Each page is given what its last form left ({@see FormFaults}).
 */
final class QueuesAdminServiceProvider extends ServiceProvider
{
    /**
     * Give the queue pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.queues.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
