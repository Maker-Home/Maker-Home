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
 * The admin screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7): the Documents screen, a
 * document with its files, its forms and its versions, in routes/web/adminDocuments.php. The menu offers
 * the Documents screen in the group Set up, to a person who may see every document.
 */
final class AdminDocumentsServiceProvider extends ServiceProvider
{
    /** Where the Documents screen stands in its group: after Notifications. */
    public const int POSITION = 88;

    /**
     * Add the Documents screen to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Documents', 'admin.documents.index', 70, PermissionKey::MessagesDocumentViewAll))->in(AdminMenuGroup::SetUp));
        });
    }

    /**
     * Give the document screens what their last form left.
     */
    public function boot(): void
    {
        View::composer('admin.documents.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
