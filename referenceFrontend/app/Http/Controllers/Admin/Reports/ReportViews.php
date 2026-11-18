<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\ApiClient\SavedViewList;

/**
 * The caller's own saved views of a report (docs/design.md ADM-1, REP-3), or those and the views other
 * people share of it, as `listSavedViews` answers them by the report's key, the oldest first, in pages of the largest size: a person keeps a few views of
 * one report, and the reading stops after {@see MOST_PAGES} pages.
 */
final readonly class ReportViews
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read of one report's views. */
    public const int MOST_PAGES = 5;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The caller's saved views of one report, and with `$mine` false the views other people share of it.
     *
     * @param  string  $reportKey  The report's key.
     * @param  bool  $mine  Whether only the caller's own.
     * @return list<SavedView>|Refusal
     */
    public function of(string $reportKey, bool $mine = true): array|Refusal
    {
        $views = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listSavedViews($reportKey, mine: $mine, cursor: $cursor, limit: self::PAGE);
            if (! $list instanceof SavedViewList) {
                return $list;
            }
            array_push($views, ...$list->items);
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $views;
    }

    /**
     * The caller's saved views of each of some reports, each report read once, in the order given.
     *
     * @param  list<string>  $reportKeys  The reports' keys.
     * @return list<SavedView>|Refusal The first refusal, where one is refused.
     */
    public function ofEach(array $reportKeys): array|Refusal
    {
        $views = [];
        foreach (array_values(array_unique($reportKeys)) as $reportKey) {
            $ofOne = $this->of($reportKey);
            if ($ofOne instanceof Refusal) {
                return $ofOne;
            }
            array_push($views, ...$ofOne);
        }

        return $views;
    }

    /**
     * One saved view of a report among them.
     *
     * @param  list<SavedView>  $views  The views of the report.
     * @param  string  $savedViewId  The view's id.
     */
    public static function find(array $views, string $savedViewId): ?SavedView
    {
        foreach ($views as $view) {
            if ($view->id === $savedViewId) {
                return $view;
            }
        }

        return null;
    }
}
