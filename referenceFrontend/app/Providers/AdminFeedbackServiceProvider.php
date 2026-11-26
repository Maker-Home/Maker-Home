<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Feedback\FeedbackList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\CheckoutVersion;
use App\Support\FeedbackWidget;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's feedback reports (docs/design.md ADM-19), in routes/web/adminFeedback.php. The menu offers
 * Feedback in the system group, last, to a person who may list the reports, and draws it disabled for anyone
 * else; it opens the list on the new reports. The list registers its declaration (docs/design.md ADM-1). The
 * version of the code the frontend runs, which the Feedback button sends with a report, is read from the
 * checkout the frontend's folder stands in, and the widget's two files from the frontend's vendor folder. Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminFeedbackServiceProvider extends ServiceProvider
{
    /** Where Feedback stands in the menu's system group: after Search. */
    public const int POSITION = 110;

    /**
     * Add Feedback to the menu, register its list, and bind the frontend's version.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CheckoutVersion::class, static fn (): CheckoutVersion => new CheckoutVersion(dirname(base_path())));
        $this->app->singleton(FeedbackWidget::class, static fn (): FeedbackWidget => new FeedbackWidget(base_path()));
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Feedback', 'admin.feedback.index', self::POSITION, 'listFeedbackReports'))->in(AdminMenuGroup::System));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(FeedbackList::declaration());
        });
    }

    /**
     * Give the pages what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.feedback.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
