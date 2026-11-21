<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionAnswer;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionReport as ReportAnswer;
use App\Http\Resources\Memberships\Money as MoneyAnswer;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\LegacySubscriptions\LegacySubscriptionFilter;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The lists of legacy subscriptions (docs/design.md PAY-53, PAY-58, R129): every subscription on record,
 * by the name of the person it pays for, kept to a filter; and one subscription's history of reports,
 * newest first.
 *
 * A row of the list names its person whole with their money, so it is given only to a caller who may see
 * both, and the rows of anyone else are left out before the list is paged. Whether a payment is late is
 * worked out for each row, so a list kept to it reads the subscriptions in batches, in order, keeping
 * those that are, until it has a page or has read {@see SCAN_LIMIT}; it then gives the page it has with a
 * cursor that goes on after the last one read.
 */
final readonly class LegacySubscriptionListing
{
    /** The most subscriptions one page reads. */
    public const int SCAN_LIMIT = 1000;

    /** The fewest subscriptions read at once. */
    private const int SMALLEST_BATCH = 100;

    /**
     * @param  LegacySubscriptionAnswers  $answers  Each row as the API gives it.
     * @param  PermissionAnswer  $permissions  Whose name and money the caller may see.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private LegacySubscriptionAnswers $answers,
        private PermissionAnswer $permissions,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the subscriptions kept to a filter.
     *
     * @param  LegacySubscriptionFilter  $filter  What the list is kept to.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<LegacySubscriptionAnswer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(LegacySubscriptionFilter $filter, PageRequest $page, Caller $caller): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->pager->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $query = $this->query($filter);
        $kept = [];
        $shown = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($page->limit, self::SMALLEST_BATCH));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['legacy_subscriptions.*', 'people.display_name'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<LegacySubscription> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            foreach ($rows as $index => $subscription) {
                $answer = $this->answers->of($subscription);
                if (! ($shown[$subscription->person_id] ??= $this->shows($caller, $answer)) || ($filter->paymentLate !== null && $answer->paymentLate !== $filter->paymentLate)) {
                    continue;
                }
                $kept[] = $answer;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $subscription)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new Page($kept, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new Page($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * One page of a subscription's history of reports, newest first by the payment company's own time. A
     * subscription the company has named by no id yet has none.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  PageRequest  $page  The page.
     * @return Page<ReportAnswer>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function reports(LegacySubscription $subscription, PageRequest $page): Page|Refusal
    {
        if ($subscription->company_reference === null) {
            return new Page([], null);
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = LegacySubscriptionReport::query()->where('plugin_id', $subscription->plugin_id)->where('subscription_reference', $subscription->company_reference)
            ->orderByDesc('reported_at')->orderByDesc('id');
        $read = $this->pager->page($query, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return new Page(array_map(static function (mixed $report): ReportAnswer {
            if (! $report instanceof LegacySubscriptionReport) {
                throw new \LogicException('A page of reports holds reports.');
            }

            return new ReportAnswer(
                $report->publicId(),
                $report->type,
                $report->payment_reference,
                $report->company_status,
                $report->refund_reference,
                $report->amount === null || $report->currency === null ? null : MoneyAnswer::of(new Money($report->amount, $report->currency)),
                $report->interval_months,
                $report->reported_at,
            );
        }, $read->items), $read->nextCursor);
    }

    /**
     * The list's query, filtered by what is stored and ordered by the person's name.
     *
     * @param  LegacySubscriptionFilter  $filter  What the list is kept to.
     * @return Builder<LegacySubscription>
     */
    private function query(LegacySubscriptionFilter $filter): Builder
    {
        $query = LegacySubscription::query()->join('people', 'people.id', '=', 'legacy_subscriptions.person_id');
        if ($filter->personId !== null) {
            $query->where('people.public_id', $filter->personId);
        }
        if ($filter->status !== null) {
            $filter->status === LegacySubscriptionStatus::Ended ? $query->whereNotNull('legacy_subscriptions.ended_at') : $query->whereNull('legacy_subscriptions.ended_at');
        }
        if ($filter->linkedBy !== null) {
            $query->where('legacy_subscriptions.linked_by', $filter->linkedBy->value);
        }

        return $query->orderBy('people.display_name')->orderBy('legacy_subscriptions.id');
    }

    /**
     * Whether the caller may see the name and the money of the person a row pays for: the one rule of who
     * is given a subscription's person, for the list and the comparison with the payment company's own.
     *
     * @param  Caller  $caller  Who asks.
     * @param  LegacySubscriptionAnswer  $answer  The row.
     */
    public function shows(Caller $caller, LegacySubscriptionAnswer $answer): bool
    {
        $classes = $this->permissions->visibleClasses($caller, $answer->person->id);

        return in_array(VisibilityClass::Name, $classes, true) && in_array(VisibilityClass::Money, $classes, true);
    }
}
