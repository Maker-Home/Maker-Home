<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\ApiClient\SavedViewList;
use Illuminate\Container\Attributes\Scoped;

/**
 * The caller's own saved views of a report (docs/design.md ADM-1, REP-3), or those and the views other
 * people share of it, as `listSavedViews` answers them by the report's key, the oldest first, in pages of the largest size: a person keeps a few views of
 * one report, and the reading stops after {@see MOST_PAGES} pages.
 */
#[Scoped]
final class ReportViews
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read of one report's views. */
    public const int MOST_PAGES = 5;

    /** @var array<string, PendingCall<SavedViewList>> The first page of a report's views asked in the pool, by the report's key and whether only the caller's own. */
    private array $asked = [];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private readonly ApiPool $pool) {}

    /**
     * Ask, in the request's pool, for the first page of the caller's saved views of one report, and with
     * `$mine` false those other people share of it, so the page sends it with its other reads; {@see of()}
     * then reads it from that call.
     *
     * @param  string  $reportKey  The report's key.
     * @param  bool  $mine  Whether only the caller's own.
     */
    public function ask(string $reportKey, bool $mine = true): void
    {
        $this->asked[self::key($reportKey, $mine)] ??= $this->pool->listSavedViews($reportKey, mine: $mine, limit: self::PAGE);
    }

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
            $asked = $page === 0 ? ($this->asked[self::key($reportKey, $mine)] ?? null) : null;
            $list = $asked !== null ? $asked->answer() : $this->pool->listSavedViews($reportKey, mine: $mine, cursor: $cursor, limit: self::PAGE)->answer();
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

    /**
     * The key a report's asked page is kept under.
     *
     * @param  string  $reportKey  The report's key.
     * @param  bool  $mine  Whether only the caller's own.
     */
    private static function key(string $reportKey, bool $mine): string
    {
        return $reportKey.($mine ? ' mine' : ' all');
    }
}
