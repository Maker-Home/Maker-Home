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
 * The admin screens of certifications (docs/design.md CERT-1, CERT-2, CERT-4, CERT-9): their menu entry in
 * the Access group, after Hardware, shown to a person who may see certifications. The routes are
 * routes/web/adminCertifications.php.
 */
final class AdminCertificationsServiceProvider extends ServiceProvider
{
    /** Where Certifications stands in the Access group: after Tools, Areas and Hardware. */
    public const int POSITION = 50;

    /**
     * Add the menu entry.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry('Certifications', 'admin.certifications.index', self::POSITION, PermissionKey::CertificationsCertificationView))->in(AdminMenuGroup::Access));
        });
    }

    /**
     * Give the certifications' pages what a refused form left.
     */
    public function boot(): void
    {
        View::composer('admin.certifications.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
