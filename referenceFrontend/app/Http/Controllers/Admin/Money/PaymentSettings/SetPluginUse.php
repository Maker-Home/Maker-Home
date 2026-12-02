<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/paymentSettings/uses`: one press of a switch of the matrix's card (docs/design.md ADM-18,
 * PAY-4): a plugin's switch in a column set to Yes or No. A Yes is added last in its column's order, which
 * its Priority changes (SetPluginPriorities). The form carries the matrix as the card drew it; the press sends it whole, with that one change, by
 * setSetting, under the version tag the card was drawn with, which asks a reauthentication each time
 * (SEC-59), so the first answer may draw the dialog that confirms it is you, and its one answer sends the
 * form again. The server checks the value: a yes it refuses, a tag that no longer matches, are drawn in the
 * card in its words, and the card is drawn from a fresh read. A form that does not say what it changes
 * sends nothing.
 */
final readonly class SetPluginUse
{
    /** The setting the matrix is saved to (paymentsPluginUses). */
    public const string SETTING = 'paymentsPluginUses';

    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'paymentUses';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send the matrix with the change.
     *
     * @param  Request  $request  The form: `matrix`, the matrix as drawn, as JSON; `use`, the column;
     *                            `pluginId`; and `change`, yes or no.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.paymentSettings.index');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $matrix = PluginUses::fromText(FormInput::text($request, 'matrix'));
        $use = PaymentPluginUse::tryFrom(FormInput::text($request, 'use'));
        $pluginId = FormInput::filled($request, 'pluginId');
        $change = UseChange::tryFrom(FormInput::text($request, 'change'));
        if ($matrix === null || $use === null || $pluginId === null || $change === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was saved. Open the page again, then press the switch.'), self::FORM, $page, []);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSetting', self::FORM, $page);
        }
        $set = $this->api->setSetting(self::SETTING, new SetSettingRequest($matrix->with($use, $pluginId, $change)->value()), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setSetting', self::FORM, $page, ['settingKey' => self::SETTING]);
        }

        return $this->outcome->done($request, $page, 'The payment settings are saved.');
    }
}
