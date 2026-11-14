<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PermissionAnswer;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportColumnType;
use App\Models\Reports\Export;
use App\Services\Audit\AuditPath;
use App\Services\Files\StoredFiles;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportView;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * The one export path (docs/design.md REP-7, AUD-2, ADM-1): every way a report's rows leave the system
 * is recorded here, as an export record and as an entry of the kind `exported` on the audit trail, with
 * who, what, how many rows and people, and to whom, in the transaction of the call that let them out.
 *
 * A download is a run's rows as the caller may see them, written as a CSV file and kept a short time
 * with its export (the purpose `reportExport`, encrypted), then answered as an attachment. Of a report
 * that holds personal data it needs the permission to export personal data, which its operation
 * declares with a proof each time; of any other, the permission to run it. A key's pull of a personal
 * report's result is an export too, as is a schedule's run for the holders of a role.
 */
final readonly class ReportExports
{
    /** What the files of downloads are kept for. */
    public const string PURPOSE = 'reportExport';

    /** The largest file of a download, in bytes. */
    public const int MAX_BYTES = 50_000_000;

    /**
     * @param  AuditPath  $audit  Records each export on the trail.
     * @param  StoredFiles  $files  Keeps a download's file.
     * @param  ReportEngine  $engine  The caller's row and key.
     * @param  PermissionAnswer  $permissions  Whether a caller holds the permission to export personal data.
     * @param  ConnectionInterface  $database  The transaction an export is recorded in.
     */
    public function __construct(
        private AuditPath $audit,
        private StoredFiles $files,
        private ReportEngine $engine,
        private PermissionAnswer $permissions,
        private ConnectionInterface $database,
    ) {}

    /**
     * Download a run's rows as the caller may see them, as a CSV file, and record it.
     *
     * @param  Caller  $caller  Who downloads.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run, done.
     * @param  ReportView  $view  The run as the caller sees it.
     * @param  ExportPath  $path  A download, or a download of personal data.
     * @param  string  $sentTo  The address it goes to.
     * @return StoredFileDownload|Refusal `exportPermissionNeeded` for a plain download of a report that
     *                                    holds personal data, or `unavailable` where no file can be kept now.
     */
    public function download(Caller $caller, ReportDefinition $definition, KeptReportRun $run, ReportView $view, ExportPath $path, string $sentTo): StoredFileDownload|Refusal
    {
        if ($path === ExportPath::Download && $definition->holdsPersonalData()) {
            return ReportEngine::exportPermissionNeeded();
        }
        $export = $this->record($caller, $definition, $run, $view, $path, $sentTo);
        $kept = $this->files->keep(self::PURPOSE, $export, self::csv($view));
        if ($kept instanceof FileRefused) {
            throw new \LogicException('A report\'s own CSV file was refused: '.$kept->reason->value);
        }
        if ($kept instanceof Refusal) {
            return $kept;
        }

        return $this->files->download(self::PURPOSE, $export, $kept->public_id, $definition->key().'-'.$run->to);
    }

    /**
     * Record the reading of a result of a report that holds personal data, once for each answer: a key's
     * pull as an export (REP-6, PRM-12), a person's as their run shown to them, each with its entry of
     * the kind `sensitiveRead` on the trail (AUD-2). Nothing is recorded for a report that holds none.
     *
     * @param  Caller  $caller  Who read.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run.
     * @param  ReportView  $view  What they read.
     * @param  string  $sentTo  The address it went to.
     */
    public function recordReading(Caller $caller, ReportDefinition $definition, KeptReportRun $run, ReportView $view, string $sentTo): void
    {
        if ($definition->holdsPersonalData()) {
            $this->record($caller, $definition, $run, $view, $caller->personId === null ? ExportPath::KeyPull : ExportPath::Shown, $sentTo);
        }
    }

    /**
     * Record a schedule's run for the holders of a role: who they were, worked out when it was sent, how
     * many rows the run found and how many people they held.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  One of the runs it made.
     * @param  int  $rowCount  How many rows the run found.
     * @param  int  $peopleCount  How many people its rows name.
     * @param  string  $sentTo  The role, and how many holders it went to.
     */
    public function recordScheduled(ReportDefinition $definition, KeptReportRun $run, int $rowCount, int $peopleCount, string $sentTo): void
    {
        $this->database->transaction(function () use ($definition, $run, $rowCount, $peopleCount, $sentTo): void {
            $export = Export::query()->create([
                'report_key' => $definition->key(),
                'report_run' => $run->publicId->value,
                'path' => ExportPath::Schedule,
                'person_id' => null,
                'integration_key_id' => null,
                'sent_to' => $sentTo,
                'row_count' => $rowCount,
                'people_count' => $peopleCount,
            ]);
            $this->audit->recordExport($export, $peopleCount, $sentTo, ['reportKey' => $definition->key(), 'rowCount' => $rowCount]);
        });
    }

    /**
     * Whether a caller holds the permission to export personal data.
     *
     * @param  Caller  $caller  Who.
     */
    public function mayExportPersonalData(Caller $caller): bool
    {
        return $this->permissions->forOperation($caller, Permission::ReportsPersonalDataExport) === true;
    }

    /**
     * Remove the files of exports made before a moment, keeping each export's record (REP-8).
     *
     * @param  \DateTimeImmutable  $before  The moment.
     * @return int How many files were removed.
     */
    public function removeFilesBefore(\DateTimeImmutable $before): int
    {
        $removed = 0;
        Export::query()->where('created_at', '<', $before->format('Y-m-d H:i:s.uP'))->whereIn('path', [ExportPath::Download->value, ExportPath::PersonalDownload->value])->orderBy('id')
            ->chunkById(200, function (Collection $exports) use (&$removed): void {
                foreach ($exports as $export) {
                    if ($this->files->of(self::PURPOSE, $export) !== []) {
                        $removed += $this->database->transaction(fn (): int => $this->files->removeAllOf(self::PURPOSE, $export));
                    }
                }
            });

        return $removed;
    }

    /**
     * Write an export's record and its entry on the trail, in the call's transaction.
     *
     * @param  Caller  $caller  For whom.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run.
     * @param  ReportView  $view  What left.
     * @param  ExportPath  $path  How.
     * @param  string  $sentTo  To where.
     */
    private function record(Caller $caller, ReportDefinition $definition, KeptReportRun $run, ReportView $view, ExportPath $path, string $sentTo): Export
    {
        [$personKey, $keyKey] = $this->engine->keysOf($caller);
        $export = Export::query()->create([
            'report_key' => $definition->key(),
            'report_run' => $run->publicId->value,
            'path' => $path,
            'person_id' => $personKey,
            'integration_key_id' => $keyKey,
            'sent_to' => $sentTo,
            'row_count' => count($view->rows),
            'people_count' => count($view->shown),
        ]);
        $this->audit->recordExport($export, count($view->shown), $sentTo, ['reportKey' => $definition->key(), 'rowCount' => count($view->rows)]);

        return $export;
    }

    /**
     * A view as a CSV file: a line of the columns' titles, then a line for each row, with the totals
     * last where the report adds anything up. A cell that a spreadsheet would read as a formula is
     * written with a quote before it, so opening the file runs nothing.
     *
     * @param  ReportView  $view  The view.
     */
    private static function csv(ReportView $view): \SplFileObject
    {
        $file = new \SplTempFileObject;
        $file->fputcsv(array_map(static fn (ReportColumn $column): string => self::cell($column->title), $view->columns), escape: '');
        foreach ($view->rows as $row) {
            $line = [];
            foreach ($view->columns as $column) {
                $value = $row->cells[$column->key] ?? null;
                $line[] = match (true) {
                    $value === null => '',
                    is_bool($value) => $value ? 'yes' : 'no',
                    $column->type === ReportColumnType::Integer => (string) $value,
                    default => self::cell((string) $value),
                };
            }
            $file->fputcsv($line, escape: '');
        }
        if ($view->totals !== []) {
            $line = [];
            foreach ($view->columns as $index => $column) {
                $line[] = isset($view->totals[$column->key]) ? (string) $view->totals[$column->key] : ($index === 0 ? 'Total' : '');
            }
            $file->fputcsv($line, escape: '');
        }
        $file->rewind();

        return $file;
    }

    /**
     * A text cell made safe to open in a spreadsheet.
     *
     * @param  string  $text  The text.
     */
    private static function cell(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
