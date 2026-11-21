<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\PaymentSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSettingRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/paymentSettings/importedPayments`: Save of one import source's row of the card Refunds of
 * imported payments (docs/design.md ADM-18, PAY-10): the payment plugin the source's payments are refunded
 * through, or none. The setting is kept by the source's name, so the row's entry alone is sent, by
 * changeSetting, under the version tag the card was drawn with, which asks a reauthentication each time
 * (SEC-59). None removes the entry. The server checks the plugin, and a refusal or a tag that no longer
 * matches is drawn beside the row in its words, with the card drawn from a fresh read.
 */
final readonly class SetImportedPaymentsPlugin
{
    /** The setting the refunds of imported payments are kept in (paymentReportsImportedPaymentsPlugin). */
    public const string SETTING = 'paymentReportsImportedPaymentsPlugin';

    /** The start of each row's form name on its page; the source's name follows it. */
    public const string FORM = 'importedRefunds.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  Where a form that names no source is answered.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send the source's entry.
     *
     * @param  Request  $request  The form: `source`, the import source's name, and `pluginId`, empty for
     *                            Not refunded here.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.paymentSettings.index');
        $source = FormInput::filled($request, 'source');
        if ($source === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Nothing was saved. Open the page again, then save.'));

            return new RedirectResponse($page, 303);
        }
        $form = self::FORM.$source;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSetting', $form, $page);
        }
        $pluginId = FormInput::filled($request, 'pluginId');
        $patch = new \stdClass;
        $patch->{$source} = $pluginId;
        $changed = $this->api->changeSetting(self::SETTING, new ChangeSettingRequest($patch), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSetting', $form, $page, ['settingKey' => self::SETTING]);
        }

        return $this->outcome->done($request, $page, $pluginId === null ? "{$source}'s payments are not refunded here." : "Where {$source}'s payments are refunded is saved.");
    }
}
