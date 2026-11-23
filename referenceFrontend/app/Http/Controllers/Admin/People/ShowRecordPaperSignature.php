<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Document;
use App\ApiClient\DocumentList;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/paperSignatures/new`: the form that records an agreement the person signed
 * on paper, with its scan (docs/design.md AGR-2, AGR-7, recordPaperSignature, setSignatureScan). It is
 * opened from the person's page, in a modal. The agreements to choose from are the documents that must be
 * signed, as the API lists them (listDocuments, `signing`), the deleted ones left out, read when the form
 * opens; the person is read with their agreements, for their name, the guardians who
 * may have signed for them and the parts their agreements take (`signers`, {@see MinorSignatures::takesGuardian()}):
 * where those hold a parent or guardian's, the paper has two parts, the member's and a parent or
 * guardian's; otherwise the one name. A paper the server refuses is drawn at the form in its words. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last
 * sent where that sending's outcome is not known, so a press after an unsure answer records no second
 * signature.
 */
final readonly class ShowRecordPaperSignature
{
    /** The page's title. */
    public const string TITLE = 'Record a paper signature';

    /** The most agreements offered: the largest page the API gives. */
    private const int AGREEMENTS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the agreements' refusal fit to show.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId, PersonInclude::Agreements->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $agreements = $this->api->listDocuments(signing: true, limit: self::AGREEMENTS);

        return new Response($this->views->make('admin.people.paperSignature', [
            'person' => $person,
            'minor' => MinorSignatures::takesGuardian($person->included?->agreements->items ?? []),
            'agreements' => $agreements instanceof DocumentList ? array_values(array_filter($agreements->items, static fn (Document $agreement): bool => $agreement->retiredAt === null)) : [],
            'agreementsRefusal' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listDocuments') : null,
            'idempotencyKey' => $this->keys->forForm($request, RecordPaperSignature::FORM),
        ])->render());
    }
}
