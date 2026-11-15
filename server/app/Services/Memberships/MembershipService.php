<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\AssignmentKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\MembershipFilter;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;

/**
 * Memberships (docs/design.md MEM-2, MEM-6, MEM-8, MEM-11, MIG-14, MIG-25, R66): the one place a
 * membership is opened, given a paid span, a span corrected, paused, resumed, ended early, ended by the
 * import, handed to another biller, found and listed. A paid span is never changed: one that ends earlier than recorded is
 * given a correction, and everything that reads a span's last paid day reads its latest correction.
 *
 * Every write of a membership's dates passes one guard, {@see guard()}, inside the write's transaction
 * and on the membership's row read again there under a shared lock, so it judges who bills the
 * membership as stored at that moment, never as a model loaded earlier says; handing a membership to
 * another biller takes the row for update, so the two take turns. While the import source bills the
 * membership only the import writes its dates, and the import never writes one this system bills.
 * Whether a write is the import's is decided from the actor, whose origin only an import run sets:
 * whatever writer a caller names, a write made by an import run is the import's, and a writer that
 * claims to be the import outside one is a bug. An admin settling a record the source no longer gives
 * writes as a settlement, in their own name, and is held to the import's side of the guard. The guard
 * sits on the unattended path and has no override. A merge moving a membership to the person kept changes no date and does not pass it.
 *
 * A membership keeps the day its present biller took charge of it, written when it is made and when it
 * is handed over (R66); nothing dated before that day is announced. A pause is refused on a plan that
 * does not allow one, except a pause the import brings, which records what the other system did.
 *
 * The people a write names are read again under a lock inside its transaction, so nothing is written
 * about a person a merge has just folded into another; the plan a household is covered by is read under
 * a shared lock, so a change of its size waits for the opening and is judged with it. A list derives each row's standing as it is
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

    /** A span's last paid day as read now, in SQL over a span aliased `spans`: its latest correction's, else its own. */
    private const string SPAN_END = 'coalesce((select corrections.paid_through from membership_period_corrections corrections where corrections.membership_period_id = spans.id order by corrections.id desc limit 1), spans.paid_through)';

    /**
     * @param  ConnectionInterface  $database  The transaction every write runs in.
     * @param  ActorContext  $actors  Who is acting, which tells the import apart.
     * @param  StandingPeople  $people  Checks the people a write names still stand, under a lock.
     * @param  Households  $households  The household a person is in, and who is in one.
     * @param  StandingService  $standings  Derives standing.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  MembershipAnnouncements  $announcements  Announces a change once.
     * @param  CursorPager  $pager  Pages and seals cursors.
     * @param  PeriodCorrections  $corrections  The day each span now ends, while its table is there.
     * @param  MembershipImportFreshness  $freshness  When the import source last brought a membership.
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
        private PeriodCorrections $corrections,
        private MembershipImportFreshness $freshness,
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
        $payer = $facts->payer ?? ($facts->household === null ? $facts->holder : $this->households->payer($facts->household));

        return $this->database->transaction(function () use ($facts, $payer): Membership|Refusal {
            $this->people->hold($facts->holder, $payer);
            $refusal = $this->householdRefusal($this->sharedPlan($facts->plan), $facts->household, $facts->holder);
            if ($refusal !== null) {
                return $refusal;
            }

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

        return $this->database->transaction(function () use ($holder, $plan, $kind, $reason, $endsOn, $by, $household, $today): Membership|Refusal {
            $this->people->hold($holder, $by);
            $refusal = $this->householdRefusal($this->sharedPlan($plan), $household, $holder);
            if ($refusal !== null) {
                return $refusal;
            }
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
            $this->announcements->announceStart($membership, $today, $holder);

            return $membership;
        });
    }

    /**
     * End an assigned membership early.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  ?string  $endsOn  Its new last day, or null for yesterday.
     * @param  string  $reason  Why.
     * @param  Person  $by  The admin.
     */
    #[\Override]
    public function end(Membership $membership, ?string $endsOn, string $reason, Person $by): Membership|Refusal
    {
        $today = $this->days->today();
        $yesterday = MembershipFacts::addDays($today, -1);
        $asked = $endsOn;
        $endsOn ??= $yesterday;
        if ($endsOn < $yesterday) {
            return StandardRefusals::malformed(['endsOn' => 'A membership is ended from yesterday on: its last day is yesterday or later.']);
        }

        return $this->database->transaction(function () use ($membership, $asked, $endsOn, $reason, $by, $today): Membership|Refusal {
            // The people first, then the membership, the order a merge takes them in.
            $holderId = Membership::query()->whereKey($membership->id)->value('person_id');
            $holder = Person::query()->whereKey($holderId)->firstOrFail();
            $this->people->hold($holder, $by);
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if ($stored->person_id !== $holder->id) {
                throw new RecordGone('The membership was moved to another person while it was being ended.');
            }
            $refusal = $this->guard($stored, $this->writerOf(MembershipWriter::Assignment));
            if ($refusal !== null) {
                return $refusal;
            }
            if ($stored->assignment_kind === null) {
                return new Refusal(RefusalCode::NotAssigned, 'Only a membership an admin assigned is ended here.', 'endMembership ends a membership assignMembership made (MEM-11); a paid one is canceled (MEM-9).');
            }
            $ended = $stored->ends_on !== null && $stored->ends_on < $today;
            if ($ended && $asked === null) {
                // An end at once sent again once it has come: the membership as it stands, unchanged.
                $membership->setRawAttributes($stored->getAttributes(), true);

                return $stored;
            }
            if ($stored->ends_on !== null && $endsOn > $stored->ends_on) {
                return $ended
                    ? new Refusal(RefusalCode::EndOnlyEarlier, 'This membership ended already, its last day '.$stored->ends_on.'.', 'An end moves earlier, never later (MEM-11), and this membership has ended.')
                    : new Refusal(RefusalCode::EndOnlyEarlier, 'An end moves earlier, never later: this membership\'s last day is '.$stored->ends_on.'.', 'The day asked is after the end the membership has (MEM-11).');
            }
            $stored->ends_on = $endsOn;
            $stored->end_reason = $reason;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $endedOn = MembershipFacts::addDays($endsOn, 1);
            if ($endedOn <= $today) {
                $this->announcements->announceEnd($stored, $endedOn, $holder);
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
        });
    }

    /**
     * End a membership the import source bills, for the import alone.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  string  $endsOn  Its last day, before today.
     */
    #[\Override]
    public function endFromImport(Membership $membership, string $endsOn): Membership|Refusal
    {
        $writer = $this->writerOf(MembershipWriter::Import);
        if ($endsOn >= $this->days->today()) {
            return StandardRefusals::malformed(['endsOn' => 'The import ends a membership on a day before today.']);
        }

        return $this->database->transaction(function () use ($membership, $endsOn, $writer): Membership|Refusal {
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->guard($stored, $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($stored->ends_on === null || $endsOn < $stored->ends_on) {
                $stored->ends_on = $endsOn;
                $stored->save();
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

            return $stored;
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
        if ($paidThrough !== null && $paidThrough < $startsOn) {
            return StandardRefusals::malformed(['paidThrough' => 'A span is paid through its first day or later.']);
        }
        $writer = $this->writerOf($writer);
        $source = $writer->periodSource();

        return $this->database->transaction(function () use ($membership, $startsOn, $paidThrough, $writer, $source): MembershipPeriod|Refusal {
            $refusal = $this->guard($this->shared($membership), $writer);
            if ($refusal !== null) {
                return $refusal;
            }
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
     * Correct a paid span that ends earlier than recorded.
     *
     * @param  MembershipPeriod  $period  The span.
     * @param  string  $paidThrough  The day it now ends.
     * @param  MembershipWriter  $writer  What corrects it.
     */
    #[\Override]
    public function correctPeriod(MembershipPeriod $period, string $paidThrough, MembershipWriter $writer): MembershipPeriodCorrection|Refusal
    {
        $writer = $this->writerOf($writer);
        $source = $writer->periodSource();

        return $this->database->transaction(function () use ($period, $paidThrough, $writer, $source): MembershipPeriodCorrection|Refusal {
            $refusal = $this->guard(Membership::query()->whereKey($period->membership_id)->sharedLock()->firstOrFail(), $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            $now = $this->paidThrough($period);
            if ($paidThrough < $period->starts_on || ($now !== null && $paidThrough >= $now)) {
                return StandardRefusals::malformed(['paidThrough' => 'A correction ends a span on or after its first day and before the day it ends now.']);
            }
            $correction = new MembershipPeriodCorrection([
                'membership_period_id' => $period->id,
                'paid_through' => $paidThrough,
                'recorded_by' => $source,
            ]);
            $correction->save();

            return $correction;
        });
    }

    /**
     * The last paid day of a span as read now.
     *
     * @param  MembershipPeriod  $period  The span.
     */
    #[\Override]
    public function paidThrough(MembershipPeriod $period): ?string
    {
        return $this->corrections->latest([$period->id])[$period->id] ?? $period->paid_through;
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
        if ($resumesOn !== null && $resumesOn <= $startsOn) {
            return StandardRefusals::malformed(['resumesOn' => 'A pause resumes after the day it starts.']);
        }
        $writer = $this->writerOf($writer);

        return $this->database->transaction(function () use ($membership, $startsOn, $resumesOn, $reason, $by, $writer): MembershipPause|Refusal {
            if ($by !== null) {
                $this->people->hold($by);
            }
            $stored = $this->shared($membership);
            $refusal = $this->guard($stored, $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($writer !== MembershipWriter::Import && ! $this->sharedPlan(Plan::query()->whereKey($stored->plan_id)->firstOrFail())->allows_pause) {
                return new Refusal(RefusalCode::PauseNotAllowed, 'This membership\'s plan does not allow a pause.', 'A membership is paused only where its plan allows it (MEM-8); allowsPause is false on this plan.');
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
        if ($resumesOn < $pause->starts_on) {
            return StandardRefusals::malformed(['resumesOn' => 'A pause resumes on the day it starts or later.']);
        }
        $writer = $this->writerOf($writer);

        return $this->database->transaction(function () use ($pause, $resumesOn, $writer): true|Refusal {
            $membership = Membership::query()->whereKey($pause->membership_id)->sharedLock()->firstOrFail();
            $refusal = $this->guard($membership, $writer);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($pause->resumes_on !== null && $pause->resumes_on <= $resumesOn) {
                return true;
            }
            $pause->resumes_on = $resumesOn;
            $pause->save();

            return true;
        });
    }

    /**
     * Hand a membership to another biller.
     *
     * @param  Membership  $membership  The membership; it is given the stored values after the change.
     * @param  MembershipBiller  $to  Who bills it from today.
     */
    #[\Override]
    public function changeBiller(Membership $membership, MembershipBiller $to): true
    {
        return $this->database->transaction(function () use ($membership, $to): true {
            $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if ($stored->billed_by !== $to) {
                $stored->billed_by = $to;
                $stored->biller_since = $this->days->today();
                $stored->save();
            }
            $membership->setRawAttributes($stored->getAttributes(), true);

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
        $brought = $this->freshness->lastBroughtAt($memberships);
        // A household's membership belongs to the household, and is answered as its payer's now (R207): the one answer standing reads too.
        $answeredAs = $this->standings->answeredAs($memberships);
        $personIds = array_values($answeredAs);
        foreach ($memberships as $membership) {
            if ($membership->assigned_by_person_id !== null) {
                $personIds[] = $membership->assigned_by_person_id;
            }
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personIds)))->get()->keyBy('id');
        $plans = Plan::query()->whereIn('id', array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->plan_id, $memberships))))->get()->keyBy('id');

        $views = [];
        foreach ($memberships as $membership) {
            $household = $membership->household_id === null ? null : $membership->household;
            $household = $household instanceof Household ? $household : null;
            /** @var Person $holder */
            $holder = $people[$answeredAs[$membership->id]];
            /** @var Plan $plan */
            $plan = $plans[$membership->plan_id];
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
                $brought[$membership->id] ?? null,
            );
        }

        return $views;
    }

    /**
     * One page of every membership, filtered, with standing derived as it is read, and kept to the
     * holders a caller may be told of before the page is cut, so its pages and cursors count nobody else
     * (R129).
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<Person>  $shownHolders  The people the caller may name, the only ones a row may be answered as, its holder or a household's payer; null for every one.
     * @return Page<MembershipView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(MembershipFilter $filter, PageRequest $page, ?array $shownHolders = null): Page|Refusal
    {
        return $this->pageOf($this->listQuery($filter, $shownHolders), $page, $filter->standing);
    }

    /**
     * Where a membership stands in the list a filter keeps (docs/design.md ADM-1, R526): the memberships
     * on either side, its place and the total, kept to the holders a caller may be told of, as a page is.
     * It is placed by its own days of the order whether or not the filter keeps it now. A list kept to one
     * standing is walked each way under {@see SCAN_LIMIT}, as its page is read, and answers no place and
     * no total. Each neighbor is answered with its holder, as a row of the list names it.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  Membership  $membership  The membership.
     * @param  ?list<Person>  $shownHolders  The people the caller may name, as {@see Page()} takes them; null for every one.
     * @return Neighbors<MembershipView>
     */
    public function neighbors(MembershipFilter $filter, Membership $membership, ?array $shownHolders = null): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($filter, $shownHolders);
        $row = Membership::query()->fromSub($this->ordered()->where('memberships.id', $membership->id), 'memberships')->firstOrFail();
        $standing = $filter->standing;
        $placed = $standing === null
            ? $this->pager->neighbors($query, $row)
            : $this->pager->neighborsKeptTo($query, $row, function (array $rows) use ($standing): array {
                /** @var list<Membership> $rows */
                $kept = [];
                foreach ($this->views($rows) as $index => $view) {
                    if ($view->standing === $standing) {
                        $kept[] = $rows[$index];
                    }
                }

                return $kept;
            }, self::SCAN_LIMIT);
        /** @var list<Membership> $beside */
        $beside = array_values(array_filter([$placed->previous, $placed->next], static fn (mixed $row): bool => $row instanceof Membership));
        $views = [];
        foreach ($this->views($beside) as $view) {
            $views[$view->membership->id] = $view;
        }

        return $placed->map(static fn (mixed $row): MembershipView => $views[$row instanceof Membership ? $row->id : 0]);
    }

    /**
     * The query of every membership a filter keeps, but for its standing, kept to the holders a caller may
     * be told of and ordered by the filter's order and then by row key, so the order is total.
     *
     * @param  MembershipFilter  $filter  The filters and the order.
     * @param  ?list<Person>  $shownHolders  The people the caller may name; null for every one.
     * @return Builder<Membership>
     */
    private function listQuery(MembershipFilter $filter, ?array $shownHolders): Builder
    {
        $inner = $this->ordered();
        if ($shownHolders !== null) {
            // The person a row is answered as: its holder, or for a household's membership the household's
            // payer now (R207), so the row is kept to the person it names.
            $shown = array_map(static fn (Person $person): int => $person->id, $shownHolders);
            $inner->where(static function (Builder $named) use ($shown): void {
                $named->where(static fn (Builder $own): Builder => $own->whereNull('memberships.household_id')->whereIn('memberships.person_id', $shown))
                    ->orWhereIn('memberships.household_id', Household::query()->select('id')->whereIn('payer_person_id', $shown));
            });
        }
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

        return $query->orderBy('id', $direction);
    }

    /**
     * One page of the memberships a person holds or has held, the newest first: each membership of one
     * person they hold, and each that covers a household they have a place in now. A household's
     * membership belongs to the household (R207): it is listed for each person in it now, and for nobody
     * who has left it, its first holder included, and each row is its payer's record (PRM-15), so the
     * others in it read it through their relationship to the payer, as any record of the payer's.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MembershipView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageForPerson(Person $person, PageRequest $page): Page|Refusal
    {
        $households = $this->households->householdKeysOn([$person->id], $this->days->today())[$person->id] ?? [];
        $query = Membership::query()->where(static function (Builder $query) use ($person, $households): void {
            $query->where(static fn (Builder $own): Builder => $own->where('person_id', $person->id)->whereNull('household_id'));
            if ($households !== []) {
                $query->orWhereIn('household_id', $households);
            }
        })->orderByDesc('id');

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
     * paid for, each span read by its latest correction and none past the membership's end, and the
     * first day, each the last day of all where it has none or no end, as {@see MembershipFacts} reads
     * them.
     *
     * @return Builder<Membership>
     */
    private function ordered(): Builder
    {
        // While the corrections' migration is pending a span is ordered by its own day.
        $end = $this->corrections->available() ? self::SPAN_END : 'spans.paid_through';

        return Membership::query()->select('memberships.*')
            ->selectRaw('coalesce(case when exists (select 1 from membership_periods spans where spans.membership_id = memberships.id) then least((select case when bool_or('.$end.' is null) then null else max('.$end.') end from membership_periods spans where spans.membership_id = memberships.id), memberships.ends_on) end, ?::date) as paid_through_order', [self::LAST_DAY])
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
            'biller_since' => $this->days->today(),
            'ends_on' => $endsOn,
            'canceled_at' => null,
            'assignment_kind' => null,
            'assignment_reason' => null,
            'assigned_by_person_id' => null,
            'end_reason' => null,
            ...$assignment,
        ]);
        $membership->save();

        return $membership;
    }

    /**
     * The writer a write is made as: the import for any write an import run makes, whatever writer the
     * caller named, since the actor's origin and not the caller says what writes (MIG-25).
     *
     * @param  MembershipWriter  $named  The writer the caller named.
     *
     * @throws \LogicException When a writer outside an import run claims to be the import.
     */
    private function writerOf(MembershipWriter $named): MembershipWriter
    {
        $fromImport = $this->actors->current()?->origin === ActorOrigin::Import;
        if ($named === MembershipWriter::Import && ! $fromImport) {
            throw new \LogicException('Only an import run writes as the import.');
        }

        return $fromImport ? MembershipWriter::Import : $named;
    }

    /**
     * The biller guard (MIG-14, MIG-25): whether a writer may write a membership's dates. While the
     * import source bills it only the import does, and an admin's settlement of a record the source no
     * longer gives; while this system bills it neither ever does.
     *
     * @param  Membership  $membership  The membership as stored, read under a lock in the write's transaction.
     * @param  MembershipWriter  $writer  What writes, as {@see writerOf()} decided it.
     * @return ?Refusal A refusal with code `inChargeElsewhere`; null when the writer may.
     */
    private function guard(Membership $membership, MembershipWriter $writer): ?Refusal
    {
        $sourceWriter = $writer === MembershipWriter::Import || $writer === MembershipWriter::Settlement;
        if ($membership->isInChargeElsewhere()) {
            return $sourceWriter ? null : $this->inChargeElsewhere(false);
        }

        return $sourceWriter ? $this->inChargeElsewhere(true) : null;
    }

    /**
     * A membership's row as stored, read under a shared lock until the transaction ends, so who bills
     * it cannot change under the write.
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     */
    private function shared(Membership $membership): Membership
    {
        return Membership::query()->whereKey($membership->id)->sharedLock()->firstOrFail();
    }

    /**
     * A plan's row as stored, read under a shared lock until the transaction ends, so a change of how
     * many people it covers waits for the write that reads it.
     *
     * @param  Plan  $plan  The plan as the caller holds it.
     */
    private function sharedPlan(Plan $plan): Plan
    {
        return Plan::query()->whereKey($plan->id)->sharedLock()->firstOrFail();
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
            : new Refusal(RefusalCode::InChargeElsewhere, 'The system being left is still in charge of this membership, so it is read-only here.', 'While the import source bills a membership its dates are written only by the import (MIG-14, MIG-25).');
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
            $counts = 'The plan covers '.$plan->people_covered.' and the household holds '.count($people).'.';

            return new Refusal(RefusalCode::StillDependedOn, 'This plan cannot cover that household. '.$counts, 'A household is covered only by a family plan that covers at least as many people as it holds, and only with the holder one of them. '.$counts);
        }

        return null;
    }
}
