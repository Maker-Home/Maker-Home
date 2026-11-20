<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeClientRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/clients/{clientId}`: change a client's name and the addresses it may send people back
 * to (`changeClient`, docs/design.md API-14), which asks for a reauthentication each time.
 *
 * The form is a page of its own ({@see ShowChangeClient}), which the client's page opens in a modal. A
 * refusal goes back to that page, never to the client's page under the modal, so the modal draws the
 * form again with the refusal; a change that was made goes on to the client's page, which says so. The
 * change goes with the client's version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class ChangeClient
{
    /** The form's name on its page. */
    public const string FORM = 'changeClient';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the client, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The client's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the client.
     *
     * @param  Request  $request  The form.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.clients.edit', ['clientId' => $clientId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeClient', self::FORM, $backTo);
        }
        $changed = $this->api->changeClient($clientId, new ChangeClientRequest(
            FormInput::text($request, 'name'),
            FormInput::lines($request, 'returnAddresses'),
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeClient', self::FORM, $backTo, ['clientId' => $clientId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.clients.show', ['clientId' => $clientId]), 'The app was saved.');
    }
}
