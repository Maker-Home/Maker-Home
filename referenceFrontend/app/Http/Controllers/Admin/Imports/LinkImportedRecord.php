<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\LinkImportedRecordRequest;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/runs/{importRunId}/links/{personId}`: link a record a run could not place to a person
 * here by hand (MIG-3, MIG-25).
 *
 * It is sent only from the confirm that named the person, reached by finding them, so no typed id is ever
 * sent. The form names the source and the record as the run listed them. The operation asks for a
 * reauthentication each time, for that person, so the dialog that confirms it is you asks it, and its one
 * answer sends the form. It goes with the idempotency key the form carries, so a second press links the
 * record once (API-4). Done or refused, the browser goes back to the run's page, a refusal in the API's
 * words.
 */
final readonly class LinkImportedRecord
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call, with the dialog for a reauthentication.
     * @param  UrlGenerator  $urls  The run's page.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Link the record.
     *
     * @param  Request  $request  The form: `pluginId`, `sourceReference` and the idempotency key.
     * @param  string  $pluginId  The import source's id.
     * @param  string  $importRunId  The run whose page the record is on.
     * @param  string  $personId  The person the confirm named.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId, string $personId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $importRunId]);
        $pluginId = FormInput::sent($request, 'pluginId') ?? '';
        $sourceReference = FormInput::sent($request, 'sourceReference') ?? '';
        $answer = $this->api->linkImportedRecord($personId, new LinkImportedRecordRequest($pluginId, $sourceReference), FormInput::filled($request, IdempotencyKeys::FIELD));

        return $this->responses->settle(
            $answer,
            'linkImportedRecord',
            $page,
            'Record linked',
            new ReauthenticationFor(['personId' => $personId], $request),
        );
    }
}
