<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\ClassReviews\ClassReviewList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The admin's class reviews (docs/design.md EVT-47), in routes/web/adminClassReviews.php. Its entry stands
 * in the Events group after No-shows, drawn disabled for a person who may not read reviews, and the list of
 * reviews registers its declaration ({@see ClassReviewList}).
 */
final class ClassReviewsAdminServiceProvider extends ServiceProvider
{
    /** Where Class reviews stands in the Events group: after No-shows. */
    public const int POSITION = NoShowsAdminServiceProvider::POSITION + 5;

    /**
     * Add Class reviews to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Class reviews', ClassReviewList::ROUTE, self::POSITION, ClassReviewList::OPERATION))->in(AdminMenuGroup::Events));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ClassReviewList::declaration());
        });
    }
}
