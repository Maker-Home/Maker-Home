<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/paymentSettings`: the Payment settings page (docs/design.md ADM-18, PAY-4, PAY-10,
 * readPaymentSettings), which says which payment company is used for what. Its first card is the matrix:
 * a row for each payment plugin that is on, its status, and a Yes or No switch in each of the three
 * columns, and each Yes of a customer column that holds more than one with its Priority in the column. Its
 * second card is the refunds of imported payments: for each import source, the payment plugin its
 * payments are refunded through, chosen from the plugins the server lists. Each press saves in place and
 * redraws its own card (public/assets/parts.js). Every switch, Priority, select and Save is drawn disabled for
 * a person who may not change settings. It makes one call.
 */
final readonly class ShowPaymentSettings
{
    /** The matrix's card, which each of its presses redraws. */
    public const string USES = 'paymentUses';

    /** The card of the refunds of imported payments, which each of its Saves redraws. */
    public const string REFUNDS = 'importedRefunds';

    /** The page's title. */
    public const string TITLE = 'Payment settings';

    /** The words of a control drawn disabled for a person who may not change settings. */
    public const string NO_PERMISSION = 'You need the permission to change settings.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $settings = $this->api->readPaymentSettings();
        if ($settings instanceof Refusal) {
            return $this->pages->refusedPage($settings, 'readPaymentSettings', self::TITLE);
        }

        return new Response($this->views->make('admin.money.paymentSettings.index', [
            'settings' => $settings,
            'uses' => PluginUses::of($settings->uses->value),
            'mayManage' => $this->access->holds(PermissionKey::SystemSettingManage),
            'mayListPeople' => $this->access->holds(PermissionKey::MembersPersonList),
            'mayViewPlugins' => $this->access->holds(PermissionKey::SystemPluginView),
        ])->render());
    }
}
