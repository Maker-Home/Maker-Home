<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\Affiliations\AffiliationTypeList;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for affiliations for a lower price (docs/design.md MEM-23): the affiliation types listed, made,
 * renamed and retired, and a person's affiliation recorded and ended from the person's page, in
 * routes/web/adminAffiliations.php. The menu offers the types beside the profile fields, in the group Set up,
 * enabled where listAffiliationTypes answers. Each page is given what its last form left ({@see FormFaults}).
 */
final class AffiliationsAdminServiceProvider extends ServiceProvider
{
    /** Where the types stand in the menu: right after the profile fields, in the group Set up. */
    public const int POSITION = 61;

    /**
     * Add the types to the menu, and register their list.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Affiliations', 'admin.affiliationTypes.index', self::POSITION, 'listAffiliationTypes'))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(AffiliationTypeList::declaration());
        });
    }

    /**
     * Give the affiliations' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.affiliations.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
