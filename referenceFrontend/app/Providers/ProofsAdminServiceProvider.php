<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin screens for proofs for a lower price (docs/design.md MEM-23): the types of proof listed, made,
 * renamed and retired, and a person's proof recorded and ended from the person's page, in
 * routes/web/adminProofs.php. The menu offers the types beside the profile fields, in the group Set up,
 * enabled where listProofTypes answers. Each page is given what its last form left ({@see FormFaults}).
 */
final class ProofsAdminServiceProvider extends ServiceProvider
{
    /** Where the types stand in the menu: right after the profile fields, in the group Set up. */
    public const int POSITION = 61;

    /**
     * Add the types to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Proof types', 'admin.proofTypes.index', self::POSITION, 'listProofTypes'))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the proofs' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.proofs.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
