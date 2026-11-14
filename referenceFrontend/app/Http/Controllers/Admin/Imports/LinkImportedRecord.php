<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\LinkImportedRecordRequest;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProofFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/imports/{importRunId}/links`: link a record a run could not place to a person here by
 * hand (docs/design.md MIG-3, MIG-25), by `linkImportedRecord`, from the record's row on the run's page.
 * The form names the source and the record as the run listed them, and the person by their id. The
 * operation asks for a fresh proof each time, for that person, so the person goes round the sign-in pages
 * and comes back to send the form again. Done or refused, the browser goes back to the run's page, a
 * refusal in the API's words with the id typed put back on the record's row. A form with no person's id
 * is refused before the API is asked.
 */
final readonly class LinkImportedRecord
{
    /** The form's field for the person's id. */
    public const string PERSON_FIELD = 'personId';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call, round the sign-in pages for a proof.
     * @param  UrlGenerator  $urls  The run's page.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Link the record.
     *
     * @param  Request  $request  The form: `providerId`, `sourceReference` and `personId`.
     * @param  string  $importRunId  The run whose page the form is on.
     */
    public function __invoke(Request $request, string $importRunId): RedirectResponse
    {
        $page = $this->urls->route('admin.imports.show', ['importRunId' => $importRunId]);
        $providerId = FormInput::sent($request, 'providerId') ?? '';
        $sourceReference = FormInput::sent($request, 'sourceReference') ?? '';
        $personId = trim(FormInput::sent($request, self::PERSON_FIELD) ?? '');
        $typed = ['sourceReference' => $sourceReference, self::PERSON_FIELD => $personId];
        if ($personId === '') {
            $missing = 'Give the id of the person here the record is.';

            return $this->answers->back(new ShownRefusal('malformed', $missing, [self::PERSON_FIELD => $missing]), $page, $typed);
        }
        $answer = $this->api->linkImportedRecord($personId, new LinkImportedRecordRequest($providerId, $sourceReference));

        return $this->answers->settle(
            $answer,
            'linkImportedRecord',
            $page,
            'The record was linked to the person. The next run brings them up to date from it.',
            new ProofFor([self::PERSON_FIELD => $personId], $request),
            $typed,
        );
    }
}
