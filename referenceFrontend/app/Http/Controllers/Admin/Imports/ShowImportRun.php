<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Imports;

use App\ApiClient\ApiClient;
use App\ApiClient\ImportRun;
use App\ApiClient\UnplacedRecordList;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One import run (docs/design.md MIG-3), by `readImportRun`: whether it wrote anything, where it stands,
 * its comparison with the source, counts and totals on both sides, how many people it brought in look
 * like someone already on record, and the records it could not place, by `listUnplacedRecords`, a page
 * at a time.
 */
final readonly class ShowImportRun
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  RefusalsForPeople  $refusals  A refused list of records as the page shows it.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the records' `cursor` in its query.
     * @param  string  $importRunId  The run's id.
     */
    public function __invoke(Request $request, string $importRunId): View|Response|RedirectResponse
    {
        $run = $this->api->readImportRun($importRunId);
        if (! $run instanceof ImportRun) {
            return $this->answers->unreadable($run, 'readImportRun', 'Import run');
        }
        $unplaced = $this->api->listUnplacedRecords($importRunId, FormInput::query($request, 'cursor'));
        $page = $this->urls->route('admin.imports.show', ['importRunId' => $importRunId]);

        return $this->views->make('admin.imports.show', [
            'run' => $run,
            'unplaced' => $unplaced instanceof UnplacedRecordList ? $unplaced->items : [],
            'unplacedRefusal' => $unplaced instanceof UnplacedRecordList ? null : $this->refusals->forPerson($unplaced, 'listUnplacedRecords'),
            'firstUnplaced' => $page,
            'nextUnplaced' => $unplaced instanceof UnplacedRecordList && $unplaced->nextCursor !== null ? $page.'?'.http_build_query(['cursor' => $unplaced->nextCursor]) : null,
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
