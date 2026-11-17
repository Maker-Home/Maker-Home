<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/reports/{reportKey}/runs/{reportRunId}/export`: gives the browser the file of a run
 * (docs/design.md REP-7, REP-8, ADM-1). A report that holds personal data is exported by
 * `exportPersonalReportRun`, which asks the person to confirm it is them each time: the browser goes back
 * to the run's page with that dialog, whose one answer sends this form again and gives the file. Any other
 * report is exported by `exportReportRun`. The file is handed on as the API gave it, as an attachment that
 * is not kept along the way. A refusal, such as a run cut short, goes back to the run's page in the API's words.
 */
final readonly class ExportReportRun
{
    /** The form's name on the run's page. */
    public const string FORM = 'export';

    /** The type a file is handed on as where the API names none of the types an export is written in. */
    private const string BYTES = 'application/octet-stream';

    /** The types an export is written in, which are handed on as they are; any other is handed on as bytes. */
    private const array EXPORT_TYPES = ['text/csv', 'text/plain', 'application/json'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The run's page.
     * @param  FormOutcome  $outcome  Where the browser goes on a refusal.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $reportKey  The report's key, from the path.
     * @param  string  $reportRunId  The run's id, from the path.
     */
    public function __invoke(Request $request, string $reportKey, string $reportRunId): Response|RedirectResponse
    {
        $page = $this->urls->route('admin.reports.run', ['reportKey' => $reportKey, 'reportRunId' => $reportRunId]);
        $report = $this->api->readReport($reportKey);
        if ($report instanceof Refusal) {
            return $this->outcome->refused($request, $report, 'readReport', self::FORM, $page);
        }
        [$file, $operation, $reauthenticationFor] = $report->holdsPersonalData
            ? [$this->api->exportPersonalReportRun($reportRunId), 'exportPersonalReportRun', ['reportRunId' => $reportRunId]]
            : [$this->api->exportReportRun($reportRunId), 'exportReportRun', null];
        if ($file instanceof Refusal) {
            return $this->outcome->refused($request, $file, $operation, self::FORM, $page, $reauthenticationFor);
        }

        return self::handedOn($file);
    }

    /**
     * The file as the browser is given it: of the type the API named where it is one an export is written
     * in and as bytes otherwise, saved under its name, and kept nowhere along the way.
     *
     * @param  FileAnswer  $file  The API's file.
     */
    public static function handedOn(FileAnswer $file): Response
    {
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, self::EXPORT_TYPES, true) ? $file->mediaType : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
