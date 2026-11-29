<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeClientRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/clients/{clientId}`: the Save of an app's page, which is its form ({@see ShowClient};
 * docs/design.md API-14): its name and the addresses it may send people back to (`changeClient`), which asks
 * for a reauthentication each time, sent as typed where either differs from what the form was drawn with (the
 * hidden fields {@see DRAWN_NAME} and {@see DRAWN_ADDRESSES}, always the app's as it stood); a form sent with
 * nothing changed calls nothing and asks nothing.
 *
 * The change goes with the app's version tag the page was drawn with ({@see RecordTags}). A refusal comes back
 * to the page in the server's words, with what was typed, or, for a reauthentication, as its dialog, drawn over
 * the page, whose one answer sends the form again whole. Each answer leads back to the app's page, keeping
 * where it was opened from, as the query carries it or, after the dialog, as the form carries it
 * ({@see OpenedFrom::keptOrSent()}), and acts in place, redrawing its head and its form ({@see ShowClient::DETAILS}).
 */
final readonly class ChangeClient
{
    /** The form's name on its page. */
    public const string FORM = 'changeClient';

    /** The hidden field of the name the form was drawn with. */
    public const string DRAWN_NAME = 'drawnName';

    /** The hidden field of the return addresses the form was drawn with, one on each line. */
    public const string DRAWN_ADDRESSES = 'drawnReturnAddresses';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The app's page.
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
        $page = $this->urls->route('admin.clients.show', ['clientId' => $clientId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeClient', self::FORM, $page);
        }
        $name = FormInput::text($request, 'name');
        $addresses = FormInput::lines($request, 'returnAddresses');
        // Fields drawn disabled post nothing: a form that sent none of them changes nothing.
        if (! $request->has('name') || trim($name) === FormInput::text($request, self::DRAWN_NAME) && array_map(trim(...), $addresses) === array_map(trim(...), FormInput::lines($request, self::DRAWN_ADDRESSES))) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $changed = $this->api->changeClient($clientId, new ChangeClientRequest($name, $addresses), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeClient', self::FORM, $page, ['clientId' => $clientId]);
        }

        return $this->outcome->done($request, $page, 'The app was saved.');
    }
}
