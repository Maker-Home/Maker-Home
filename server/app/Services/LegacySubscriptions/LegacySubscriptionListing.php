<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionResource;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionReport as ReportResource;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\LegacySubscriptions\LegacySubscriptionFilter;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * The lists of legacy subscriptions (docs/design.md PAY-53, PAY-58, R129): every subscription on record,
 * by the name of the person it pays for, kept to a filter; and one subscription's history of reports,
 * newest first.
 *
 * Every filter and the cut to the caller are applied before the page is cut (docs/design.md API-5). A row
 * names its person whole with their money, so it is given only to a caller who may see both: for a caller
 * who does not see them of everyone, the permission function is asked of the person of every subscription
 * the filters keep, {@see BATCH} people at a time, and the people shown are a condition of the query.
 * Whether a payment is late is decided by one rule ({@see LegacySubscriptionResources::paymentLate()}), so a
 * list kept to it asks it of every active subscription the other filters keep, a few statements each, and
 * the late ones are a condition of the query. The table stops growing once the move is done.
 */
final readonly class LegacySubscriptionListing
{
    /** How many people, or subscriptions, a fact is asked of at once. */
    private const int BATCH = 500;

    /**
     * @param  LegacySubscriptionResources  $resources  Each row as the API gives it.
     * @param  Authorizer  $permissions  Whose money the caller may see of one person.
     * @param  BatchVisibility  $visible  Whose money the caller may see of many people at once.
     * @param  RecordAuthorization  $authorization  Whether the caller sees them of everyone.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private LegacySubscriptionResources $resources,
        private Authorizer $permissions,
        private BatchVisibility $visible,
        private RecordAuthorization $authorization,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the subscriptions kept to a filter.
     *
     * @param  LegacySubscriptionFilter  $filter  What the list is kept to.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<LegacySubscriptionResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(LegacySubscriptionFilter $filter, PageRequest $page, Caller $caller): Page|Refusal
    {
        $query = $this->query($filter);
        if (! $this->seesEveryone($caller)) {
            $query->whereRaw('legacy_subscriptions.person_id = any(?::bigint[])', [self::keys($this->peopleShown($query, $caller))]);
        }
        if ($filter->paymentLate !== null) {
            $late = self::keys($this->lateAmong($query));
            $filter->paymentLate
                ? $query->whereRaw('legacy_subscriptions.id = any(?::bigint[])', [$late])
                : $query->whereRaw('NOT (legacy_subscriptions.id = any(?::bigint[]))', [$late]);
        }
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;
        $read = $this->pager->page($paged, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return $read->withItems(array_map(function (mixed $subscription): LegacySubscriptionResource {
            if (! $subscription instanceof LegacySubscription) {
                throw new \LogicException('A page of subscriptions holds subscriptions.');
            }

            return $this->resources->of($subscription);
        }, $read->items));
    }

    /**
     * One page of a subscription's history of reports, newest first by the payment company's own time. A
     * subscription the company has named by no id yet has none.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  PageRequest  $page  The page.
     * @return Page<ReportResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function reports(LegacySubscription $subscription, PageRequest $page): Page|Refusal
    {
        if ($subscription->provider_reference === null) {
            return Page::empty($page);
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = LegacySubscriptionReport::query()->where('plugin_id', $subscription->plugin_id)->where('subscription_reference', $subscription->provider_reference)
            ->orderByDesc('reported_at')->orderByDesc('id');
        $read = $this->pager->page($query, $page);
        if ($read instanceof Refusal) {
            return $read;
        }

        return $read->withItems(array_map(static function (mixed $report): ReportResource {
            if (! $report instanceof LegacySubscriptionReport) {
                throw new \LogicException('A page of reports holds reports.');
            }

            return new ReportResource(
                $report->publicId(),
                $report->type,
                $report->payment_reference,
                $report->provider_status,
                $report->refund_reference,
                $report->amount === null || $report->currency === null ? null : MoneyResource::of(new Money($report->amount, $report->currency)),
                $report->interval_months,
                $report->reported_at,
            );
        }, $read->items));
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

        return $query->select(['legacy_subscriptions.*', 'people.display_name'])->orderBy('people.display_name')->orderBy('legacy_subscriptions.id');
    }

    /**
     * Whether the caller sees the money of everyone, so no row is cut.
     *
     * @param  Caller  $caller  Who asks.
     */
    private function seesEveryone(Caller $caller): bool
    {
        return $this->authorization->checkAllRecordsUnstamped($caller, VisibilityClass::Money->getVisibilityPermission()) === true;
    }

    /**
     * The row keys of the people of a query's subscriptions whose money the caller may see, the
     * permission function asked of {@see BATCH} of them at a time.
     *
     * @param  Builder<LegacySubscription>  $query  The list's query; it is not changed.
     * @param  Caller  $caller  Who asks.
     * @return list<int>
     */
    private function peopleShown(Builder $query, Caller $caller): array
    {
        $shown = [];
        $people = Person::query()->whereIn('id', (clone $query)->reorder()->select('legacy_subscriptions.person_id')->toBase());
        $people->chunkById(self::BATCH, function (Collection $batch) use ($caller, &$shown): void {
            /** @var list<Person> $those */
            $those = array_values($batch->all());
            $seen = $this->visible->listVisibleClasses($caller, $those);
            foreach ($those as $person) {
                if (self::seesBoth($seen[$person->public_id] ?? [])) {
                    $shown[] = $person->id;
                }
            }
        });

        return $shown;
    }

    /**
     * The row keys of a query's subscriptions whose payment is late now, asked of every active one,
     * {@see BATCH} read at a time.
     *
     * @param  Builder<LegacySubscription>  $query  The list's query; it is not changed.
     * @return list<int>
     */
    private function lateAmong(Builder $query): array
    {
        $late = [];
        $after = 0;
        do {
            /** @var list<LegacySubscription> $batch */
            $batch = array_values((clone $query)->reorder()->whereNull('legacy_subscriptions.ended_at')->where('legacy_subscriptions.id', '>', $after)
                ->orderBy('legacy_subscriptions.id')->limit(self::BATCH)->get()->all());
            foreach ($batch as $subscription) {
                if ($this->resources->paymentLate($subscription)) {
                    $late[] = $subscription->id;
                }
            }
            $after = $batch === [] ? $after : $batch[count($batch) - 1]->id;
        } while (count($batch) === self::BATCH);

        return $late;
    }

    /**
     * Some row keys as one bound value of an array of keys.
     *
     * @param  list<int>  $keys  The keys.
     */
    private static function keys(array $keys): string
    {
        return '{'.implode(',', $keys).'}';
    }

    /**
     * Whether the caller sees the money of the person a row pays for: the one rule of who is given a
     * subscription's person, for the list and the comparison with the payment company's own.
     *
     * @param  Caller  $caller  Who asks.
     * @param  LegacySubscriptionResource  $answer  The row.
     */
    public function shows(Caller $caller, LegacySubscriptionResource $answer): bool
    {
        return self::seesBoth($this->permissions->visibleClasses($caller, $answer->person->id));
    }

    /**
     * Whether the classes a caller sees of a person hold the money; the person is a mention.
     *
     * @param  list<VisibilityClass>  $classes  The classes seen.
     */
    private static function seesBoth(array $classes): bool
    {
        return in_array(VisibilityClass::Money, $classes, true);
    }
}
