<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportLineType;
use App\ApiClient\Omitted;
use App\ApiClient\SettleGoneImportRecordRequest;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/runs/{importRunId}/settlements`: settle a record linked here that the source no longer
 * gives (docs/design.md MIG-3, R117), by `settleGoneImportRecord`, from its row on the run's page behind a
 * confirm that says what follows: the record is listed and counted no more, and for a membership, where a
 * last day is given, each of its spans that reads later is corrected to it. A last day left empty changes
 * nothing of the membership. The operation asks for a reauthentication each time. Done or refused, the browser
 * goes back to the run's page, at the page of the records the form was sent from, a refusal in the
 * API's words with the day typed put back on the row.
 */
final readonly class SettleGoneImportRecord
{
    /** The form's field for a membership's last day. */
    public const string ENDS_ON_FIELD = 'endsOn';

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
     * Settle the record.
     *
     * @param  Request  $request  The confirmed form: `pluginId`, `type`, `sourceReference` and, for a
     *                            membership, `endsOn` (a day, or empty), with the page of the records it
     *                            was sent from (`cursor`).
     * @param  string  $pluginId  The import source's id, which the address names.
     * @param  string  $importRunId  The run whose page the record is on.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId): RedirectResponse
    {
        $cursor = FormInput::sent($request, ShowImportRun::CURSOR);
        $page = $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $importRunId, ...($cursor === null || $cursor === '' ? [] : [ShowImportRun::CURSOR => $cursor])]);
        $sourceReference = FormInput::sent($request, ShowImportRun::RECORD) ?? '';
        $endsOn = FormInput::filled($request, self::ENDS_ON_FIELD);
        $typed = [ShowImportRun::RECORD => $sourceReference, self::ENDS_ON_FIELD => $endsOn ?? ''];
        $type = ImportLineType::tryFrom(FormInput::sent($request, 'type') ?? '');
        if ($type === null) {
            return $this->answers->back(new ShownRefusal('malformed', 'Nothing was changed. Use the button in the record\'s row on the import run\'s page.'), $page, $typed);
        }
        $body = new SettleGoneImportRecordRequest(
            FormInput::sent($request, 'pluginId') ?? '',
            $type,
            $sourceReference,
            $type === ImportLineType::Memberships && $endsOn !== null ? $endsOn : Omitted::Field,
        );

        return $this->answers->settle(
            $this->api->settleGoneImportRecord($body),
            'settleGoneImportRecord',
            $page,
            'The record is marked as resolved. It is off the list and out of the counts.',
            new ReauthenticationFor([], $request),
            $typed,
        );
    }
}
