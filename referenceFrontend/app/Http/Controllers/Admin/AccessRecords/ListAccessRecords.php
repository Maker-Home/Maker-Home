<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\AccessRecords;

use App\ApiClient\AccessRecordList;
use App\ApiClient\ApiClient;
use App\ApiClient\ListAccessRecordsReason;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/accessRecords`: the access record read (listAccessRecords, docs/design.md ACC-13, SEC-8),
 * newest first, one page of the API's list for each page drawn. It is filtered by person, tool, area,
 * hardware, result, reason and time, as the operation takes them. The operation asks for a recent
 * reauthentication: without one the page is drawn under the dialog that confirms it is you, and is
 * opened again once it is given. Each person, tool, area and piece of hardware is drawn as the API
 * answered it, and one it gave as null is not shown. The server alone limits a steward to their area.
 */
final readonly class ListAccessRecords
{
    /** The operation the page reads. */
    public const string OPERATION = 'listAccessRecords';

    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['personId', 'toolId', 'areaId', 'hardwareId', 'allowed', 'reason', 'checkedAtFrom', 'checkedAtBefore'];

    /** The filters that hold a moment, typed in the organization's time zone. */
    private const array MOMENTS = ['checkedAtFrom', 'checkedAtBefore'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $moments = $this->time->typedMoments($filters, self::MOMENTS);
        $list = $moments instanceof ShownRefusal ? $moments : $this->api->listAccessRecords(
            personId: $filters['personId'] ?? null,
            toolId: $filters['toolId'] ?? null,
            areaId: $filters['areaId'] ?? null,
            hardwareId: $filters['hardwareId'] ?? null,
            allowed: self::allowed($filters['allowed'] ?? null),
            reason: ListAccessRecordsReason::tryFrom($filters['reason'] ?? ''),
            checkedAtFrom: $moments['checkedAtFrom'] ?? null,
            checkedAtBefore: $moments['checkedAtBefore'] ?? null,
            cursor: $cursor,
        );
        $refused = null;
        if ($list instanceof ShownRefusal) {
            $refused = $list;
        } elseif (! $list instanceof AccessRecordList) {
            $refused = $this->reauthentications->roundTrip($this->refusals->forPerson($list, self::OPERATION), self::OPERATION, [], $request);
            if ($refused instanceof RedirectResponse) {
                return $refused;
            }
        }

        return new Response($this->views->make('admin.accessRecords.index', [
            'records' => $list instanceof AccessRecordList ? $list->items : [],
            'filters' => $filters,
            'reasons' => ListAccessRecordsReason::cases(),
            'listRefusal' => $refused,
            'next' => $list instanceof AccessRecordList && $list->nextCursor !== null ? $this->urls->route('admin.accessRecords', [...$filters, 'cursor' => $list->nextCursor]) : null,
            'first' => $cursor === null ? null : $this->urls->route('admin.accessRecords', $filters),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }

    /**
     * The result filter as the operation takes it: only the checks that allowed, only those that
     * refused, or both where the choice is neither.
     *
     * @param  ?string  $given  The choice as the query gave it: `true`, `false`, or anything else for both.
     */
    private static function allowed(?string $given): ?bool
    {
        return match ($given) {
            'true' => true,
            'false' => false,
            default => null,
        };
    }
}
