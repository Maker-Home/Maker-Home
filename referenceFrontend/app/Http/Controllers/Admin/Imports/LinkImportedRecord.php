<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\LinkImportedRecordRequest;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/runs/{importRunId}/links/{personId}`: link a record a run could not place to a person
 * here by hand (docs/design.md MIG-3, MIG-25), by `linkImportedRecord`. It is sent only from the confirm
 * that named the person ({@see ConfirmImportLink}), which the person reached by finding them
 * ({@see FindPersonToLink}), so no typed id is ever sent. The form names the source and the record as the
 * run listed them. The operation asks for a reauthentication each time, for that person, so the dialog that
 * confirms it is you asks it, and its one answer sends the form. Done or refused, the browser goes back to
 * the run's page, a refusal in the API's words.
 */
final readonly class LinkImportedRecord
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call, with the dialog for a reauthentication.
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
     * @param  Request  $request  The form: `pluginId` and `sourceReference`.
     * @param  string  $pluginId  The import source's id, which the address names.
     * @param  string  $importRunId  The run whose page the record is on.
     * @param  string  $personId  The person the confirm named.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId, string $personId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $importRunId]);
        $pluginId = FormInput::sent($request, 'pluginId') ?? '';
        $sourceReference = FormInput::sent($request, 'sourceReference') ?? '';
        $answer = $this->api->linkImportedRecord($personId, new LinkImportedRecordRequest($pluginId, $sourceReference));

        return $this->answers->settle(
            $answer,
            'linkImportedRecord',
            $page,
            'The record is linked to the person. The next import updates their details from it.',
            new ReauthenticationFor(['personId' => $personId], $request),
        );
    }
}
