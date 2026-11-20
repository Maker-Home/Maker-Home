<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeIntegrationKeyRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/keys/{integrationKeyId}`: change a key's name and how often it is expected to call, or
 * that it is not (`changeIntegrationKey`, docs/design.md INT-14). A key's permissions are not changed: a
 * key with others is a new key.
 *
 * The form is a page of its own ({@see ShowChangeIntegrationKey}), which the key's page opens in a modal.
 * A refusal goes back to that page, never to the key's page under the modal, so the modal draws the form
 * again with the refusal; a change that was made goes on to the key's page, which says so. The change goes
 * with the key's version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class ChangeIntegrationKey
{
    /** The form's name on its page. */
    public const string FORM = 'changeKey';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the key, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where a refusal found before the API is asked is kept for the form.
     * @param  UrlGenerator  $urls  The key's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the key.
     *
     * @param  Request  $request  The form.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.keys.edit', ['integrationKeyId' => $integrationKeyId]);
        $every = FormInput::wholeNumber($request, 'heartbeatIntervalSeconds', 'Enter a whole number of seconds.');
        if ($every instanceof ShownRefusal) {
            $this->feedback->refused($every, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeIntegrationKey', self::FORM, $backTo);
        }
        $changed = $this->api->changeIntegrationKey($integrationKeyId, new ChangeIntegrationKeyRequest(FormInput::text($request, 'name'), $every), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeIntegrationKey', self::FORM, $backTo, ['integrationKeyId' => $integrationKeyId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId]), 'The key was changed.');
    }
}
