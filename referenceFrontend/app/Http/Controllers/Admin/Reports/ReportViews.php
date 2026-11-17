<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\ApiClient\SavedViewList;

/**
 * The caller's own saved views (docs/design.md ADM-1, REP-3), as `listSavedViews` answers them, the
 * oldest first. The operation takes no report's key yet, so the views of one report are kept from the
 * caller's whole list here, read in pages of the largest size: a person keeps a few views, and the walk
 * stops after {@see MOST_PAGES} pages.
 */
final readonly class ReportViews
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read. */
    public const int MOST_PAGES = 5;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * Every saved view of the caller's.
     *
     * @return list<SavedView>|Refusal
     */
    public function all(): array|Refusal
    {
        $views = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listSavedViews($cursor, self::PAGE);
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
     * The caller's saved views of one report.
     *
     * @param  string  $reportKey  The report's key.
     * @return list<SavedView>|Refusal
     */
    public function of(string $reportKey): array|Refusal
    {
        $views = $this->all();

        return $views instanceof Refusal ? $views : array_values(array_filter($views, static fn (SavedView $view): bool => $view->reportKey === $reportKey));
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
