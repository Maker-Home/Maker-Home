<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiClient;
use App\ApiClient\RecordAffiliationRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/affiliations`: record an affiliation for a lower price on a person (docs/design.md
 * MEM-23, recordAffiliation): its type and the day it runs out. Nothing of the document is sent. The affiliation is
 * sent with the idempotency key the form's page drew, so a second press records no second affiliation (API-4). A
 * refusal goes back to the form, in the server's words at the field it names; a save redraws the Affiliations
 * card of the person's page.
 */
final readonly class RecordAffiliation
{
    /** The form's name on its page. */
    public const string FORM = 'recordAffiliation';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.affiliations.create', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $made = $this->api->recordAffiliation($personId, new RecordAffiliationRequest(FormInput::text($request, 'affiliationTypeId'), FormInput::text($request, 'runsOutOn')), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'recordAffiliation', self::FORM, $backTo);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]), ShowPerson::AFFILIATIONS);
    }
}
