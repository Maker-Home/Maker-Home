<?php

declare(strict_types=1);

namespace App\Providers;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as BladeView;

/**
 * The admin's Payment settings page (docs/design.md ADM-18), in routes/web/adminPaymentSettings.php. The
 * menu offers it last in the money group, to a person who may view settings. The page is given what its
 * last form left ({@see FormFaults}).
 */
final class AdminPaymentSettingsServiceProvider extends ServiceProvider
{
    /** Where the entry stands in the money group: last, after the shadow billing. */
    public const int POSITION = 60;

    /**
     * Add the entry to the menu.
     */
    #[\Override]
    public function register(): void
    {
        $this->callAfterResolving(AdminMenu::class, static function (AdminMenu $menu): void {
            $menu->add((new AdminMenuEntry(ShowPaymentSettings::TITLE, 'admin.paymentSettings.index', self::POSITION, PermissionKey::SystemSettingView))->in(AdminMenuGroup::Money));
        });
    }

    /**
     * Give the page what its last form left.
     */
    public function boot(): void
    {
        View::composer('admin.money.paymentSettings.*', static function (BladeView $view): void {
            $view->with('faults', FormFaults::fromSession(app(Session::class)));
        });
    }
}
