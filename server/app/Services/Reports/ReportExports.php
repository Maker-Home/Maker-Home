<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\HookAnnouncer;
use App\Contracts\PermissionAnswer;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Services\Audit\AuditPath;
use App\Services\Files\StoredFiles;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportView;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Collection;

/**
 * The one export path (docs/design.md REP-7, AUD-2, ADM-1): every way a report's rows leave the system
 * is recorded here, as an export record and as an entry of the type `exported` on the audit trail, with
 * who, what, how many rows and people, and to whom, in the transaction of the call that let them out.
 *
 * A download is a run's rows as the caller may see them, written as a CSV file and kept a short time
 * with its export (the purpose `reportExport`, encrypted), then answered as an attachment. Of a report
 * that holds personal data it needs the permission to export personal data, which its operation
 * declares with a reauthentication each time; of any other, the permission to run it. A key's pull of a personal
 * report's result is an export too, as is a schedule's run for the holders of a role, which names the
 * schedule, its day and its maker, and is recorded once for one schedule and day.
 *
 * Each export recorded announces the hook `report.exported` in its transaction, with ids and counts
 * alone, so the board is told of a person's download of personal data (D127).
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
     * @param  ConnectionResolverInterface  $connections  The transaction an export is recorded in. Its default connection is asked at each call.
     * @param  HookAnnouncer  $hooks  Announces each export.
     * @param  ReportDefinitions  $definitions  The name of an export's report.
     */
    public function __construct(
        private AuditPath $audit,
        private StoredFiles $files,
        private ReportEngine $engine,
        private PermissionAnswer $permissions,
        private ConnectionResolverInterface $connections,
        private HookAnnouncer $hooks,
        private ReportDefinitions $definitions,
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
     * the type `sensitiveRead` on the trail (AUD-2). Nothing is recorded for a report that holds none.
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
     * Record a schedule's sending to the holders of a role, once for the schedule and the day: who they
     * were, worked out when it was sent, how many rows the run found and how many people they held, the
     * schedule, its day and its maker, for whom the system sent it: a person, or an integration key. A second record of the same day
     * records nothing, so a sending finished by a later run is one export.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  string  $day  The day it was sent for, `Y-m-d`.
     * @param  ActedBy  $maker  Who made it: a person, or an integration key.
     * @param  KeptReportRun  $run  One of the runs it made.
     * @param  int  $rowCount  How many rows the run found.
     * @param  int  $peopleCount  How many people its rows name.
     * @param  string  $sentTo  The role, and how many holders it went to.
     */
    public function recordScheduled(ReportDefinition $definition, ReportSchedule $schedule, string $day, ActedBy $maker, KeptReportRun $run, int $rowCount, int $peopleCount, string $sentTo): void
    {
        $this->connections->connection()->transaction(function () use ($definition, $schedule, $day, $maker, $run, $rowCount, $peopleCount, $sentTo): void {
            if (Export::query()->where('report_schedule', $schedule->public_id)->where('schedule_day', $day)->exists()) {
                return;
            }
            $export = Export::query()->create([
                'report_key' => $definition->key(),
                'report_run' => $run->publicId->value,
                'path' => ExportPath::Schedule,
                'person_id' => $maker->person?->id,
                'integration_key_id' => $maker->key?->id,
                'sent_to' => $sentTo,
                'row_count' => $rowCount,
                'people_count' => $peopleCount,
                'report_schedule' => $schedule->public_id,
                'schedule_day' => $day,
            ]);
            $this->audit->recordExport($export, $peopleCount, $sentTo, ['reportKey' => $definition->key(), 'rowCount' => $rowCount, 'reportScheduleId' => $schedule->public_id]);
            $this->announce($export, $maker->person?->public_id, $maker->key?->public_id);
        });
    }

    /**
     * The name of the report an export is of, for a notice that names it; null for an export not found
     * or a report the catalogue no longer holds.
     *
     * @param  string  $exportPublicId  The export's public id.
     */
    public function reportNameOf(string $exportPublicId): ?string
    {
        $key = Export::query()->where('public_id', $exportPublicId)->value('report_key');

        return is_string($key) ? $this->definitions->find($key)?->name() : null;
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
                        $removed += $this->connections->connection()->transaction(fn (): int => $this->files->removeAllOf(self::PURPOSE, $export));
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
        /** @var Export $export */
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
        $this->announce($export, $caller->personId?->value, $caller->personId === null ? $caller->integrationKeyId?->value : null);

        return $export;
    }

    /**
     * Announce an export recorded, in its transaction: its ids, its path and its counts, and nothing
     * of what its rows held.
     *
     * @param  Export  $export  The export.
     * @param  ?string  $personId  The public id of the person it was for; null for a key alone.
     * @param  ?string  $integrationKeyId  The public id of the key that pulled it; null for a person.
     */
    private function announce(Export $export, ?string $personId, ?string $integrationKeyId): void
    {
        $this->hooks->announce(HookName::ReportExported, [
            'exportId' => $export->public_id,
            'reportRunId' => $export->report_run,
            'personId' => $personId,
            'integrationKeyId' => $integrationKeyId,
            'reportScheduleId' => $export->report_schedule,
            'reportKey' => $export->report_key,
            'path' => $export->path->value,
            'rowCount' => $export->row_count,
            'peopleCount' => $export->people_count,
            'personalDownload' => $export->path === ExportPath::PersonalDownload,
        ]);
    }

    /**
     * A view as a CSV file: a line of the columns' titles, then a line for each row, with the totals
     * last where the report adds anything up. A cell is written by its value, whatever its column
     * declares: a whole number as it is, an amount of money as its amount and its currency, and every text through {@see cell()}, so a text a spreadsheet
     * would read as a formula is written with a quote before it and opening the file runs nothing.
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
                    $value instanceof Money => self::cell($value->amount.' '.$value->currency),
                    is_int($value) => (string) $value,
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
