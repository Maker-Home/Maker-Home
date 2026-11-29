<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\Admin\ProfileFields\ProfileFieldList;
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
 * The admin screens for the organization's own profile fields (docs/design.md MEM-13): each listed, made,
 * changed and deleted, in routes/web/adminProfileFields.php. The menu offers them, in the group Set up,
 * to every admin, since their read, listProfileFields, answers anyone, and the pages draw New, Save and
 * Delete disabled for a person who may not call theirs. The list of fields registers its declaration, so a
 * field's page steps through it (ADM-1). Each page is given what its last form left ({@see FormFaults}).
 */
final class AdminProfileFieldsServiceProvider extends ServiceProvider
{
    /** Where the fields stand in the menu: after Event categories, before Documents, in the group Set up. */
    public const int POSITION = 60;

    /**
     * Add the fields to the menu, and register the list of fields.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(ProfileFieldList::declaration());
        });
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Profile fields', 'admin.profileFields.index', self::POSITION, 'listProfileFields'))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the fields' pages what their last form left.
     */
    public function boot(): void
    {
        View::composer(['admin.profileFields.*'], static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
