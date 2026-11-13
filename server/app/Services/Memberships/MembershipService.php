<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Memberships\MembershipFilter;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;

/**
 * Memberships (docs/design.md MEM-6, MEM-8, MEM-11, MIG-14, MIG-25): the one place a membership is
 * opened, given a paid span, paused, resumed, found and listed.
 *
 * Every write of a membership's dates passes one guard first, {@see guard()}: while the import source
 * bills the membership only the import and an admin's assignment write them, and the import never
 * writes one this system bills. The import is known by its actor's origin, which only an import run
 * sets, so no caller can claim to be it. The guard sits on the unattended path and has no override. A
 * merge moving a membership to the person kept changes no date and does not pass it.
 *
 * The people a write names are read again under a lock inside its transaction, so nothing is written
 * about a person a merge has just folded into another. A list derives each row's standing as it is
 * read, never from a stored value; a list asked for one standing reads rows in order until it has a
 * page of them or has read {@see SCAN_LIMIT} rows, and then gives the page it has, perhaps short, with
 * the cursor after the last row it read.
 */
final readonly class MembershipService implements Memberships
{
    /** How many rows one call of a list filtered by standing reads at most. */
    public const int SCAN_LIMIT = 1000;

    /** The day that sorts after every real one, for a membership with no such day or no end. */
    private const string LAST_DAY = '9999-12-31';

    /**
     * @param  ConnectionInterface  $database  The transaction every write runs in.
     * @param  ActorContext  $actors  Who is acting, which tells the import apart.
     * @param  StandingPeople  $people  Checks the people a write names still stand, under a lock.
     * @param  Households  $households  The household a person is in, and who is in one.
     * @param  StandingService  $standings  Derives standing.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  MembershipAnnouncements  $announcements  Announces a change once.
     * @param  CursorPager  $pager  Pages and seals cursors.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ActorContext $actors,
        private StandingPeople $people,
        private Households $households,
        private StandingService $standings,
        private MembershipDays $days,
        private MembershipAnnouncements $announcements,
        private CursorPager $pager,
    ) {}

    /**
     * Open a membership with no paid span.
     *
     * @param  NewMembership  $facts  The facts.
     */
    #[\Override]
    public function open(NewMembership $facts): Membership|Refusal
    {
        $fromImport = $this->actors->current()?->origin === ActorOrigin::Import;
        if ($fromImport !== ($facts->billedBy === MembershipBiller::ImportSource)) {
            return $this->inChargeElsewhere($fromImport);
        }
        $refusal = $this->householdRefusal($facts->plan, $facts->household, $facts->holder);
        if ($refusal !== null) {
            return $refusal;
        }
        $payer = $facts->payer ?? ($facts->household === null ? $facts->holder : $this->households->payer($facts->household));

        return $this->database->transaction(function () use ($facts, $payer): Membership {
            $this->people->hold($facts->holder, $payer);

            return $this->save($facts->holder, $facts->plan, $payer, $facts->household, $facts->billedBy, $facts->endsOn);
        });
    }

    /**
     * Assign a membership without charge.
     *
     * @param  Person  $holder  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  AssignmentKind  $kind  The kind.
     * @param  string  $reason  Why.
     * @param  ?string  $endsOn  Its last day, or null.
     * @param  Person  $by  The admin.
     */
    #[\Override]
    public function assign(Person $holder, Plan $plan, AssignmentKind $kind, string $reason, ?string $endsOn, Person $by): Membership|Refusal
    {
        $today = $this->days->today();
        if ($endsOn !== null && $endsOn < $today) {
            return StandardRefusals::malformed(['endsOn' => 'A membership ends today or later.']);
        }
        $household = $plan->isFamilyPlan() ? $this->households->of($holder) : null;
        if ($household !== null && $this->householdRefusal($plan, $household, $holder) !== null) {
            // A household larger than the plan covers: the holder alone is covered.
            $household = null;
        }

        return $this->database->transaction(function () use ($holder, $plan, $kind, $reason, $endsOn, $by, $household, $today): Membership {
            $this->people->hold($holder, $by);
            $membership = $this->save($holder, $plan, $holder, $household, MembershipBiller::Here, $endsOn, [
                'assignment_kind' => $kind,
                'assignment_reason' => $reason,
                'assigned_by_person_id' => $by->id,
            ]);
            $period = new MembershipPeriod([
                'membership_id' => $membership->id,
                'starts_on' => $today,
                'paid_through' => $endsOn,
                'recorded_by' => PeriodSource::Assignment,
            ]);
            $period->save();
            $this->announcements->announceOnce($membership, HookName::MembershipStarted, $today, $holder->public_id);

            return $membership;
        });
    }

    /**
     * Record a paid span.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  Its first day.
     * @param  ?string  $paidThrough  Its last paid day, or null.
     * @param  MembershipWriter  $writer  What records it.
     */
    #[\Override]
    public function recordPeriod(Membership $membership, string $startsOn, ?string $paidThrough, MembershipWriter $writer): MembershipPeriod|Refusal
    {
        $refusal = $this->guard($membership, $writer);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($paidThrough !== null && $paidThrough < $startsOn) {
            return StandardRefusals::malformed(['paidThrough' => 'A span is paid through its first day or later.']);
        }
        $source = $writer->periodSource();

        return $this->database->transaction(static function () use ($membership, $startsOn, $paidThrough, $source): MembershipPeriod {
            $period = new MembershipPeriod([
                'membership_id' => $membership->id,
                'starts_on' => $startsOn,
                'paid_through' => $paidThrough,
                'recorded_by' => $source,
            ]);
            $period->save();

            return $period;
        });
    }

    /**
     * Pause a membership.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $startsOn  The first day paused.
     * @param  ?string  $resumesOn  The first day not paused, or null.
     * @param  string  $reason  Why.
     * @param  ?Person  $by  Who asked.
     * @param  MembershipWriter  $writer  What writes it.
     */
    #[\Override]
    public function pause(Membership $membership, string $startsOn, ?string $resumesOn, string $reason, ?Person $by, MembershipWriter $writer = MembershipWriter::Pause): MembershipPause|Refusal
    {
        $refusal = $this->guard($membership, $writer);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($resumesOn !== null && $resumesOn <= $startsOn) {
            return StandardRefusals::malformed(['resumesOn' => 'A pause resumes after the day it starts.']);
        }

        return $this->database->transaction(function () use ($membership, $startsOn, $resumesOn, $reason, $by): MembershipPause {
            if ($by !== null) {
                $this->people->hold($by);
            }
            $pause = new MembershipPause([
                'membership_id' => $membership->id,
                'starts_on' => $startsOn,
                'resumes_on' => $resumesOn,
                'reason' => $reason,
                'paused_by_person_id' => $by?->id,
            ]);
            $pause->save();

            return $pause;
        });
    }

    /**
     * Resume a paused membership on a day.
     *
     * @param  MembershipPause  $pause  The pause.
     * @param  string  $resumesOn  The first day not paused.
     * @param  MembershipWriter  $writer  What writes it.
     */
    #[\Override]
    public function resume(MembershipPause $pause, string $resumesOn, MembershipWriter $writer = MembershipWriter::Pause): true|Refusal
    {
        $membership = Membership::query()->whereKey($pause->membership_id)->firstOrFail();
        $refusal = $this->guard($membership, $writer);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($resumesOn < $pause->starts_on) {
            return StandardRefusals::malformed(['resumesOn' => 'A pause resumes on the day it starts or later.']);
        }
        if ($pause->resumes_on !== null && $pause->resumes_on <= $resumesOn) {
            return true;
        }

        return $this->database->transaction(static function () use ($pause, $resumesOn): true {
            $pause->resumes_on = $resumesOn;
            $pause->save();

            return true;
        });
    }

    /**
     * A membership by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    #[\Override]
    public function find(string $publicId): ?Membership
    {
        return Membership::query()->where('public_id', $publicId)->first();
    }

    /**
     * The pauses of a membership, the oldest first.
     *
     * @param  Membership  $membership  The membership.
     * @return list<MembershipPause>
     */
    public function pauses(Membership $membership): array
    {
        return array_values(MembershipPause::query()->where('membership_id', $membership->id)->orderBy('id')->get()->all());
    }

    /**
     * Everything an answer about some memberships names, with each one's standing now, in their order.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<MembershipView>
     */
    public function views(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $now = $this->days->now();
        $facts = $this->standings->factsOf($memberships);
        $standings = $this->standings->standingsAt($memberships, $now);
        $personIds = [];
        foreach ($memberships as $membership) {
            $personIds[] = $membership->person_id;
            if ($membership->assigned_by_person_id !== null) {
                $personIds[] = $membership->assigned_by_person_id;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personIds)))->get()->keyBy('id');
        $plans = Plan::query()->whereIn('id', array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->plan_id, $memberships))))->get()->keyBy('id');
        $householdIds = array_values(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships), static fn (?int $id): bool => $id !== null));
        $households = Household::query()->whereIn('id', $householdIds)->get()->keyBy('id');

        $views = [];
        foreach ($memberships as $membership) {
            /** @var Person $holder */
            $holder = $people[$membership->person_id];
            /** @var Plan $plan */
            $plan = $plans[$membership->plan_id];
            /** @var ?Household $household */
            $household = $membership->household_id === null ? null : $households[$membership->household_id];
            /** @var ?Person $assigner */
            $assigner = $membership->assigned_by_person_id === null ? null : $people[$membership->assigned_by_person_id];
            $views[] = new MembershipView(
                $membership,
                $holder,
                $plan,
                $household?->publicId(),
                $assigner?->publicId(),
                $facts[$membership->id],
                $standings[$membership->id],
            );
        }

        return $views;
    }

    /**
     * One page of every membership, filtered, with standing derived as it is read.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MembershipView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(MembershipFilter $filter, PageRequest $page): Page|Refusal
    {
        $inner = $this->ordered();
        if ($filter->planId !== null) {
            $inner->whereIn('memberships.plan_id', Plan::query()->select('id')->where('public_id', $filter->planId));
        }
        if ($filter->householdId !== null) {
            $inner->whereIn('memberships.household_id', Household::query()->select('id')->where('public_id', $filter->householdId));
        }
        $query = Membership::query()->fromSub($inner, 'memberships');
        $sort = $filter->sort;
        $direction = $sort === null || $sort->isDescending() ? 'desc' : 'asc';
        if ($sort !== null) {
            $query->orderBy($sort->column(), $direction);
        }
        $query->orderBy('id', $direction);

        return $this->pageOf($query, $page, $filter->standing);
    }

    /**
     * One page of the memberships that cover a person, held by them or covering their household, the
     * newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MembershipView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageForPerson(Person $person, PageRequest $page): Page|Refusal
    {
        $household = $this->households->of($person);
        $query = Membership::query()
            ->where(static function (Builder $query) use ($person, $household): void {
                $query->where('person_id', $person->id);
                if ($household !== null) {
                    $query->orWhere('household_id', $household->id);
                }
            })
            ->orderByDesc('id');

        return $this->pageOf($query, $page, null);
    }

    /**
     * One page of a query of memberships, kept to one standing where one is asked for.
     *
     * @param  Builder<Membership>  $query  The query, filtered and ordered by columns that end in `id`.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?Standing  $standing  The standing kept, or null for every row.
     * @return Page<MembershipView>|Refusal
     */
    private function pageOf(Builder $query, PageRequest $page, ?Standing $standing): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->pager->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $kept = [];
        $read = 0;
        while (true) {
            $chunk = $standing === null ? $page->limit : min(self::SCAN_LIMIT - $read, max($page->limit, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<Membership> $rows */
            $rows = array_values($paginator->items());
            $views = $this->views($rows);
            $read += count($rows);
            foreach ($views as $index => $view) {
                if ($standing !== null && $view->standing !== $standing) {
                    continue;
                }
                $kept[] = $view;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->seal($paginator->getCursorForItem($rows[$index])));
                }
            }
            $next = $paginator->nextCursor();
            if ($next === null) {
                return new Page($kept, null);
            }
            if ($standing === null || $read >= self::SCAN_LIMIT) {
                return new Page($kept, $this->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * A cursor sealed as the caller is given it.
     *
     * @param  Cursor  $cursor  Laravel's cursor.
     */
    private function seal(Cursor $cursor): string
    {
        return $this->pager->seal($cursor);
    }

    /**
     * Every membership with the two days a list can be ordered by, derived from its spans: the last day
     * paid for and the first day, each the last day of all where it has none or no end.
     *
     * @return Builder<Membership>
     */
    private function ordered(): Builder
    {
        return Membership::query()->select('memberships.*')
            ->selectRaw('coalesce((select case when bool_or(spans.paid_through is null) then null else max(spans.paid_through) end from membership_periods spans where spans.membership_id = memberships.id), ?::date) as paid_through_order', [self::LAST_DAY])
            ->selectRaw('coalesce((select min(spans.starts_on) from membership_periods spans where spans.membership_id = memberships.id), ?::date) as started_on_order', [self::LAST_DAY]);
    }

    /**
     * Write a membership's row.
     *
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  The plan.
     * @param  Person  $payer  Who pays.
     * @param  ?Household  $household  The household it covers.
     * @param  MembershipBiller  $billedBy  Who bills it.
     * @param  ?string  $endsOn  Its last day.
     * @param  array<string, mixed>  $assignment  The assignment's columns, where it is one.
     */
    private function save(Person $holder, Plan $plan, Person $payer, ?Household $household, MembershipBiller $billedBy, ?string $endsOn, array $assignment = []): Membership
    {
        $membership = new Membership([
            'person_id' => $holder->id,
            'plan_id' => $plan->id,
            'payer_person_id' => $payer->id,
            'household_id' => $household?->id,
            'billed_by' => $billedBy,
            'ends_on' => $endsOn,
            'canceled_at' => null,
            'assignment_kind' => null,
            'assignment_reason' => null,
            'assigned_by_person_id' => null,
            ...$assignment,
        ]);
        $membership->save();

        return $membership;
    }

    /**
     * The biller guard (MIG-14, MIG-25): whether a writer may write a membership's dates.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipWriter  $writer  What would write.
     * @return ?Refusal A refusal with code `inChargeElsewhere`; null when the writer may.
     *
     * @throws \LogicException When the import writes from anything but an import run.
     */
    private function guard(Membership $membership, MembershipWriter $writer): ?Refusal
    {
        if ($writer === MembershipWriter::Import && $this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run writes as the import.');
        }
        if ($membership->isInChargeElsewhere()) {
            return in_array($writer, [MembershipWriter::Import, MembershipWriter::Assignment], true) ? null : $this->inChargeElsewhere(false);
        }

        return $writer === MembershipWriter::Import ? $this->inChargeElsewhere(true) : null;
    }

    /**
     * The refusal of the biller guard.
     *
     * @param  bool  $toImport  Whether the import is refused, a membership this system is in charge of.
     */
    private function inChargeElsewhere(bool $toImport): Refusal
    {
        return $toImport
            ? new Refusal(RefusalCode::InChargeElsewhere, 'This system is in charge of this membership, so the import does not write it.', 'The import writes only a membership the import source bills (MIG-25).')
            : new Refusal(RefusalCode::InChargeElsewhere, 'The system being left is still in charge of this membership, so it is read-only here.', 'While the import source bills a membership its dates are written only by the import and by an admin\'s assignment (MIG-14, MIG-25).');
    }

    /**
     * Why a household cannot be covered by a membership on a plan, if it cannot.
     *
     * @param  Plan  $plan  The plan.
     * @param  ?Household  $household  The household, or null for none.
     * @param  Person  $holder  Who holds the membership.
     */
    private function householdRefusal(Plan $plan, ?Household $household, Person $holder): ?Refusal
    {
        if ($household === null) {
            return null;
        }
        $people = $this->households->people($household);
        $ids = array_map(static fn (Person $person): int => $person->id, $people);
        if (! $plan->isFamilyPlan() || count($people) > $plan->people_covered || ! in_array($holder->id, $ids, true)) {
            return new Refusal(RefusalCode::StillDependedOn, 'This plan cannot cover that household.', 'A household is covered only by a family plan that covers at least as many people as it holds, and only with the holder one of them.');
        }

        return null;
    }
}
