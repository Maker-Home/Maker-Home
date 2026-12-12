<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiPool;
use App\ApiClient\ImportRun;
use App\ApiClient\ImportRunState;
use App\ApiClient\ImportRunType;
use App\ApiClient\Plugin;
use App\ApiClient\UnplacedRecord;
use App\ApiClient\UnplacedRecordList;
use App\Http\Controllers\Admin\Plugins\PluginImportRunList;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/plugins/{pluginId}/runs/{importRunId}`: one import run's page, a record's page with no field of
 * its own under its head (docs/design.md ADM-1, MIG-3), by `readImportRun`. Opened from the runs on its
 * plugin's page, whose address its link carries ({@see PluginImportRunList}), it steps through that plugin's
 * runs as they were filtered (readImportRunNeighbors); opened from another page of the admin screens, Back
 * alone leads there ({@see OpenedFrom}); opened any other way, Back alone leads to its plugin's page. It
 * shows whether it wrote anything, where it stands,
 * how many records it made, changed, left as they were and was refused writing (worded as what it would
 * do, for a dry run), its type and, for an incremental run, the moment it read changes since (MIG-6), why
 * it failed, for a full run alone its comparison with the source, counts and totals on both sides,
 * how many people it brought in look like someone already on record, and the records it could not
 * place, by `listUnplacedRecords`, a page at a time. To a person the API says may run imports, a line the
 * API says can be linked leads to finding its person ({@see FindPersonToLink}), a record linked by hand
 * offers the undo of a link made by mistake ({@see UnlinkImportedRecord}), and a record the source no
 * longer gives is settled ({@see SettleGoneImportRecord}); one settled says so.
 *
 * A finished full dry run of every record offers the real run of the same source as the head's one act, to a
 * person the API says may run imports, behind a confirm that names the source and says it writes, drawn
 * disabled with the kit's words for anyone else. The page stands under
 * its source's own page (R575), and the source is named by `readPlugin`, which answers its name to anyone
 * who may see its runs. A run of another source than the address names is not found.
 *
 * Undo the link and Mark as resolved act in place (public/assets/parts.js): each carries the page of the
 * records it was pressed on and redraws the records with the run's counts ({@see RECORDS}). What each did
 * is said as the notice; a refusal of one is drawn in its record's row, or, for a record no longer on the
 * page and for any other form's refusal, as the notice. The real run starts another run and leads to its
 * page, so its confirm is a page of its own.
 */
final readonly class ShowImportRun
{
    /** The part that holds the records that need a look, with their pager. */
    public const string LIST = 'unplacedList';

    /** The part that holds the run's facts and counts. */
    public const string DETAILS = 'runFacts';

    /** What settling a record or undoing its link redraws: the records, and the counts they leave. */
    public const string RECORDS = self::LIST.' '.self::DETAILS;

    /** The query's field, and each record's form's, that names the page of the records. */
    public const string CURSOR = 'cursor';

    /** What Back says where the page was not opened from its plugin's runs and its plugin's name cannot be read. */
    public const string BACK_TO = 'The import plugin';

    /** The field of each record's form that names its record, kept for the page a refusal comes back to. */
    public const string RECORD = 'sourceReference';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  RefusalsForPeople  $refusals  A refused list of records as the page shows it.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Stepping  $stepping  The way to step through the runs the page was opened from.
     * @param  IdempotencyKeys  $keys  The real run's idempotency key.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Stepping $stepping,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and the records' `cursor` in its query.
     * @param  string  $pluginId  The import source's id, which the address names.
     * @param  string  $importRunId  The run's id.
     *
     * @throws NotFoundHttpException When the run is of another source than the address names.
     */
    public function __invoke(Request $request, string $pluginId, string $importRunId): View|Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $run = $this->pool->readImportRun($importRunId)->answer();
        if (! $run instanceof ImportRun) {
            return $this->responses->unreadable($run, 'readImportRun', 'Import run');
        }
        if ($run->pluginId !== $pluginId) {
            throw new NotFoundHttpException;
        }
        $cursor = FormInput::query($request, self::CURSOR);
        // Once the run is given and is the plugin's, what is still to place and the plugin, together.
        $askedUnplaced = $this->pool->listUnplacedRecords($importRunId, $cursor, returnTotalSize: true);
        $askedSource = $this->pool->readPlugin($pluginId);
        $unplaced = $askedUnplaced->answer();
        $page = $this->urls->route('admin.plugins.runs.show', ['pluginId' => $pluginId, 'importRunId' => $importRunId]);
        $source = $askedSource->answer();
        $sourceName = $source instanceof Plugin ? $source->name : null;
        // The neighbors are read once the run is given, and only where its plugin's runs opened it.
        $steps = $this->stepping->steps($request, PluginImportRunList::ROUTE, PluginImportRunList::OPERATION, $importRunId, 'admin.plugins.runs.show', 'importRunId', ['pluginId' => $pluginId])
            ?? OpenedFrom::backAlone($request, $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]), $sourceName ?? self::BACK_TO);
        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::RECORD);
        $onPage = $unplaced instanceof UnplacedRecordList ? array_map(static fn (UnplacedRecord $record): string => $record->sourceReference, $unplaced->items) : [];
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, $onPage, true) ? $refusedFor : null;

        return $this->views->make('admin.imports.show', [
            'run' => $run,
            'sourceName' => $sourceName,
            'steps' => $steps,
            'realRunReady' => $run->dryRun && $run->personId === null && $run->state === ImportRunState::Finished && $run->type === ImportRunType::Full,
            'realRunKey' => $this->keys->forFormSentBack($request, StartImportRun::REAL_FORM),
            'unplaced' => $unplaced instanceof UnplacedRecordList ? $unplaced->items : [],
            'unplacedRefusal' => $unplaced instanceof UnplacedRecordList ? null : $this->refusals->forPerson($unplaced, 'listUnplacedRecords'),
            'unplacedPage' => $unplaced instanceof UnplacedRecordList ? $unplaced : null,
            'firstUnplaced' => $page,
            'previousUnplaced' => $unplaced instanceof UnplacedRecordList && $unplaced->previousCursor !== null ? $page.'?'.http_build_query([self::CURSOR => $unplaced->previousCursor]) : null,
            'nextUnplaced' => $unplaced instanceof UnplacedRecordList && $unplaced->nextCursor !== null ? $page.'?'.http_build_query([self::CURSOR => $unplaced->nextCursor]) : null,
            'cursor' => $cursor,
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
            'notice' => $this->feedback->notice(),
        ]);
    }

    /**
     * A run's title, by its type: "A full run", "An incremental run", or "A run for one person".
     *
     * @param  ImportRun  $run  The run.
     */
    public static function title(ImportRun $run): string
    {
        return match (true) {
            $run->personId !== null => 'A run for one person',
            $run->type === ImportRunType::Incremental => 'An incremental run',
            default => 'A full run',
        };
    }

    /**
     * What a run did, or for a dry run what a real run would do, in words: how many records it made,
     * changed, found as the source has them and was refused writing.
     *
     * @param  ImportRun  $run  The run.
     */
    public static function whatItDid(ImportRun $run): string
    {
        return $run->dryRun
            ? "Would add {$run->madeCount}, change {$run->changedCount}, leave {$run->unchangedCount} unchanged and skip {$run->refusedCount}"
            : "Added {$run->madeCount}, changed {$run->changedCount}, left {$run->unchangedCount} unchanged, skipped {$run->refusedCount}";
    }
}
