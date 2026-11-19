<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/plugins/{pluginId}/runs/{importRunId}/links/{personId}`: undo a link made by mistake (docs/design.md
 * MIG-25), by `unlinkImportedRecord`, from the row of the record linked by hand on the run's page, behind
 * a confirm that says what follows: the person's details stay as they stand, the source is no longer in
 * charge of them, and the record waits to be linked again by hand. The operation asks for a reauthentication
 * each time, for that person. Done or refused, the browser goes back to the run's page, at the page of
 * the records the form was sent from, a refusal in the API's words beside the record's row.
 */
final readonly class UnlinkImportedRecord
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
     * Undo the link.
     *
     * @param  Request  $request  The confirmed form: `pluginId`, the source whose link is undone, with the
     *                            record's reference and the page of the records it was sent from.
     * @param  string  $pluginId  The import source's id, which the address names.
     * @param  string  $importRunId  The run whose page the record is on.
     * @param  string  $personId  The person the record is linked to.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId, string $personId): RedirectResponse
    {
        $pluginId = FormInput::sent($request, 'pluginId') ?? '';
        $cursor = FormInput::sent($request, ShowImportRun::CURSOR);
        $sourceReference = FormInput::sent($request, ShowImportRun::RECORD);

        return $this->answers->settle(
            $this->api->unlinkImportedRecord($personId, $pluginId),
            'unlinkImportedRecord',
            $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $importRunId, ...($cursor === null || $cursor === '' ? [] : [ShowImportRun::CURSOR => $cursor])]),
            'The link was undone. The person\'s details stay as they are, and later imports no longer update them.',
            new ReauthenticationFor(['personId' => $personId, 'pluginId' => $pluginId], $request),
            $sourceReference === null ? [] : [ShowImportRun::RECORD => $sourceReference],
        );
    }
}
