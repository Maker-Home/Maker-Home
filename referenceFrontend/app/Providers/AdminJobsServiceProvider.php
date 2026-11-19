<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Jobs\JobQueueList;
use App\Http\Controllers\Admin\Jobs\ScheduledJobRunList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The jobs screens' part of the admin screens: their menu entry, offered to a person who may view the
 * jobs, and the declarations of the background tasks ({@see JobQueueList}) and the task runs
 * ({@see ScheduledJobRunList}). Their routes are routes/web/adminJobs.php.
 */
final class AdminJobsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the menu. */
    public const int POSITION = 71;

    /**
     * Add the menu entry, and the lists to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs', 60, PermissionKey::SystemJobView))->in(AdminMenuGroup::System));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(JobQueueList::declaration());
            $lists->add(ScheduledJobRunList::declaration());
        });
    }
}
