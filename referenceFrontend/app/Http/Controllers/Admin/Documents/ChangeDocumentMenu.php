<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/documents/{documentId}/menu`: Add to the menu or Remove from the menu, from the card Where
 * it is shown (docs/design.md CNT-1, CNT-7, POR-15, changeDocument), with `inMenu` alone, which writes no
 * version, and back to the document's page, where that card is redrawn. A document in the menu is listed on
 * the member's Documents. The button sends the value it sets, so a second press sets the same and changes
 * nothing more. It goes with the document's version tag the button was drawn with ({@see RecordTags}), so a
 * press over a change made meanwhile is refused. A refusal is shown in the card in the API's words.
 */
final readonly class ChangeDocumentMenu
{
    /** The form's name on the page. */
    public const string FORM = 'documentMenu';

    /** The field of the value the button sets: "1" to add it to the menu, "0" to remove it. */
    public const string FIELD = 'inMenu';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The document's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the value it sets and the tag it was drawn with.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDocument', self::FORM, $shown);
        }
        $inMenu = FormInput::text($request, self::FIELD) === '1';
        $changed = $this->api->changeDocument($documentId, new ChangeDocumentRequest(inMenu: $inMenu), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDocument', self::FORM, $shown);
        }

        return $this->outcome->done($request, $shown, $inMenu ? 'The document was added to the menu.' : 'The document was removed from the menu.');
    }
}
