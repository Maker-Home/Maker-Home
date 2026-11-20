<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Documents\DocumentsList;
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
 * The admin screens for documents (docs/design.md CNT-1 to CNT-4, CNT-7, AGR-1 to AGR-3): the Documents
 * screen, a document with its files, its forms, its signing and its versions, in
 * routes/web/adminDocuments.php. The menu offers the Documents screen in the group Set up, to a person who
 * may see every document or manage agreements: it is the one place agreements are written too, since an
 * agreement is a document that must be signed. The list registers its declaration ({@see DocumentsList}).
 */
final class AdminDocumentsServiceProvider extends ServiceProvider
{
    /** Where the Documents screen stands in its group: after Notifications. */
    public const int POSITION = 88;

    /**
     * Add the Documents screen to the menu, and its list to the registered lists.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Documents', 'admin.documents.index', 70, PermissionKey::MessagesDocumentViewAll, PermissionKey::MembersAgreementManage))->in(AdminMenuGroup::SetUp));
        });
        $this->callAfterResolving(ListRegistry::class, static function (ListRegistry $lists): void {
            $lists->add(DocumentsList::declaration());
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
