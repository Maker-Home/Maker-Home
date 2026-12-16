<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Document;
use App\ApiClient\DocumentList;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use App\Support\Portal\MinorSignatures;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/paper-signatures/new`: the page that records an agreement the person signed
 * on paper, with its scan (docs/design.md AGR-2, AGR-7, D317, recordPaperSignature, setSignatureScan): an
 * act's page that is its form, opened from the Agreements card of the person's page, with Back alone to
 * that page, carrying the list it was opened from ({@see ChangeProgram::listOf()}), Record where Save stands,
 * and no More and no Discard. Without the permission to record one its fields and Record are drawn disabled
 * with the kit's sentence ({@see NoPermission}); the API still decides when the form is sent. The agreements to choose from are the documents that must be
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

    /** The id of the page's form, which the head's Record sends. */
    public const string FORM_ID = 'paperSignatureForm';

    /** The most agreements offered: the largest page the API gives. */
    private const int AGREEMENTS = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the agreements' refusal fit to show.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the person may call `recordPaperSignature`.
     * @param  UrlGenerator  $urls  The person's page, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::Agreements->value)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $agreements = $this->pool->listDocuments(signing: true, limit: self::AGREEMENTS)->answer();
        $fromList = OpenedFrom::keptOrSent($request);

        return new Response($this->views->make('admin.people.paperSignature', [
            'person' => $person,
            'minor' => MinorSignatures::takesGuardian($person->included?->agreements->items ?? []),
            'agreements' => $agreements instanceof DocumentList ? array_values(array_filter($agreements->items, static fn (Document $agreement): bool => $agreement->retiredAt === null)) : [],
            'agreementsRefusal' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listDocuments') : null,
            'idempotencyKey' => $this->keys->forForm($request, RecordPaperSignature::FORM),
            'fromList' => $fromList,
            'steps' => Steps::backAlone($this->urls->route(ShowPerson::ROUTE, ['personId' => $person->id, ...$fromList]), $person->displayName),
            'saveWhyOff' => $this->access->mayCall('recordPaperSignature') ? null : NoPermission::WORDS,
        ])->render());
    }
}
