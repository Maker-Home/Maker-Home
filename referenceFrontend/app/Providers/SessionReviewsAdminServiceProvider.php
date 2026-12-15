<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Reviews\SessionReviewList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's session reviews (docs/design.md EVT-47), in routes/web/adminReviews.php. Its entry stands
 * in the Events group as Reviews, after Demand, drawn disabled for a person who may not read reviews, and the list of
 * reviews registers its declaration ({@see SessionReviewList}).
 */
final class SessionReviewsAdminServiceProvider extends ServiceProvider
{
    /** Where Reviews stands in the Events group: after Demand. */
    public const int POSITION = 30;

    /**
     * Add Reviews to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Reviews', SessionReviewList::ROUTE, self::POSITION, SessionReviewList::OPERATION))->in(AdminMenuGroup::ProgramsAndSessions));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(SessionReviewList::declaration());
        });
    }
}
