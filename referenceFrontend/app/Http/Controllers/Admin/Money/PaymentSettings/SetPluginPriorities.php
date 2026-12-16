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
 * `POST /admin/payment-settings/priorities`: the Priority of each Yes in the customer columns of the
 * matrix's card (docs/design.md ADM-18, PAY-4), 1 being drawn first and chosen first at a checkout. With
 * script a change of one number sends the form at once; without it the card's one Save sends every
 * number. Each column takes the order its numbers give (PluginUses::prioritized()): a plugin whose number
 * alone changed takes that place and the others keep their order around it. The form carries the matrix
 * as the card drew it, and the matrix is sent whole with the new orders by setSetting, under the version
 * tag the card was drawn with, which asks a reauthentication each time (SEC-59). Where a column's numbers
 * give no one order, nothing is sent, and the card is drawn again with the words at that column. A
 * refusal of the server, or a tag that no longer matches, is drawn in the card in its words, with the
 * card drawn from a fresh read.
 */
final readonly class SetPluginPriorities
{
    /** The form's id on its page, which each Priority names. */
    public const string FORM_ID = 'paymentPriorities';

    /** The field that holds each number, by use and then by the plugin's id. */
    public const string FIELD = 'priorities';

    /** The words at a column whose numbers give no one order. */
    public const string USED_ONCE = 'Each priority is used once.';

    /** The customer columns, the ones that keep an order. */
    public const array ORDERED = [PaymentPluginUse::RecurringCharges, PaymentPluginUse::SinglePayments];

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
     * Send the matrix with each customer column in the order its numbers give.
     *
     * @param  Request  $request  The form: `matrix`, the matrix as drawn, as JSON, and `priorities`, the
     *                            number of each Yes by use and by the plugin's id.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.paymentSettings.index');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, SetPluginUse::FORM, $page);
        }
        $matrix = PluginUses::fromText(FormInput::text($request, 'matrix'));
        $sent = FormInput::group($request, self::FIELD);
        if ($matrix === null || $sent === []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Open the page again, then save.'), SetPluginUse::FORM, $page, []);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSetting', SetPluginUse::FORM, $page);
        }
        $faults = [];
        foreach (self::ORDERED as $use) {
            $ordered = $matrix->prioritized($use, self::numbers($sent, $use));
            if ($ordered === null) {
                $faults[$use->value] = self::USED_ONCE;
            } else {
                $matrix = $ordered;
            }
        }
        if ($faults !== []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved.', $faults), SetPluginUse::FORM, $page, []);
        }
        $set = $this->api->setSetting(SetPluginUse::SETTING, new SetSettingRequest($matrix->value()), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setSetting', SetPluginUse::FORM, $page, ['settingKey' => SetPluginUse::SETTING]);
        }

        return $this->outcome->done($request, $page, 'Payment settings saved');
    }

    /**
     * The numbers sent for one column, by the plugin's id; a value that is not a whole number is left out,
     * so that plugin keeps its place.
     *
     * @param  array<array-key, mixed>  $sent  What the form sent under `priorities`, by use.
     * @param  PaymentPluginUse  $use  The column.
     * @return array<string, int>
     */
    private static function numbers(array $sent, PaymentPluginUse $use): array
    {
        $column = $sent[$use->value] ?? null;
        $numbers = [];
        foreach (is_array($column) ? $column : [] as $id => $number) {
            $whole = is_string($number) ? FormInput::wholeNumberOf($number) : null;
            if (is_string($id) && $whole !== null) {
                $numbers[$id] = $whole;
            }
        }

        return $numbers;
    }
}
