<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Violations\ViolationStatus;
use App\Enums\Violations\ViolationThreshold;
use App\Jobs\Violations\SendViolationNotice;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\Violations\ViolationFilters;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationSettings;
use App\Support\Violations\ViolationTally;
use App\Support\Violations\ViolationText;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The violations recorded on people (docs/design.md VIO-2 to VIO-10), and the one home of whether a violation
 * counts and of a person's points (VIO-3), each worked out when asked and never stored (P6).
 *
 * A violation counts from the moment it happened for the days it keeps, and then no longer; one withdrawn
 * counts for nothing. A person's points are the sum of the points of their counting violations, and the
 * threshold they reach is read against the two settings as they stand now. Recording a violation, withdrawing
 * one and recording a review each run in one transaction that holds the person's row, so two recordings for
 * one person are counted one after the other and a threshold reached is announced once. Each announces its hook
 * in that transaction, and a recording or a withdrawal whose violation tells the person pushes its notice there
 * too ({@see SendViolationNotice}), so a rollback sends nothing. Reaching a threshold applies nothing by itself
 * (VIO-4): it puts the person on the board's task list, which reads the facts afresh.
 */
final readonly class Violations
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The SQL of the moment a violation stops counting. */
    private const string COUNTS_UNTIL = '(violations.occurred_at + make_interval(days => violations.counts_for_days))';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  The two thresholds.
     * @param  KeyColumns  $keyColumns  Writes who acted: an admin, or an integration key.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  Dispatcher  $jobs  Pushes the notice to the person.
     * @param  LoggerInterface  $log  Says what was done, by ids.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private KeyColumns $keyColumns,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * The moment now.
     */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }

    /**
     * The moment a violation stops counting: when it happened and its days after.
     *
     * @param  Violation  $violation  The violation.
     */
    public static function countsUntil(Violation $violation): CarbonImmutable
    {
        return $violation->occurred_at->addDays($violation->counts_for_days);
    }

    /**
     * Where a violation stands at a moment: withdrawn, counting, or no longer counting.
     *
     * @param  Violation  $violation  The violation.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public static function statusAt(Violation $violation, \DateTimeInterface $at): ViolationStatus
    {
        if ($violation->withdrawn_at !== null) {
            return ViolationStatus::Withdrawn;
        }

        return $violation->occurred_at <= $at && self::countsUntil($violation) > $at ? ViolationStatus::Counting : ViolationStatus::Expired;
    }

    /**
     * Whether a violation counts at a moment, as {@see statusAt()} judges it.
     *
     * @param  Violation  $violation  The violation.
     * @param  \DateTimeInterface  $at  The moment.
     */
    public static function countsAt(Violation $violation, \DateTimeInterface $at): bool
    {
        return self::statusAt($violation, $at) === ViolationStatus::Counting;
    }

    /**
     * The suspension threshold and the ending threshold, as set now.
     *
     * @return array{0: int, 1: int}
     */
    public function thresholds(): array
    {
        return [$this->settings->integer(ViolationSettings::SUSPEND_AT_POINTS), $this->settings->integer(ViolationSettings::END_AT_POINTS)];
    }

    /**
     * A person's tally now.
     *
     * @param  Person  $person  The person.
     */
    public function tallyOf(Person $person): ViolationTally
    {
        [$suspendAt, $endAt] = $this->thresholds();
        $row = self::counting(Violation::query(), $this->now())->where('person_id', $person->id)
            ->selectRaw('count(*) AS counting, coalesce(sum(points), 0) AS points')->toBase()->first();
        /** @var ?object{counting: int|string, points: int|string} $row */

        return new ViolationTally((int) ($row->counting ?? 0), (int) ($row->points ?? 0), $suspendAt, $endAt);
    }

    /**
     * The people whose points are at or over the suspension threshold now, each with their points, in one
     * statement.
     *
     * @return array<int, int> Each person's points by their row key.
     */
    public function peopleAtThreshold(): array
    {
        [$suspendAt] = $this->thresholds();
        $points = [];
        foreach (self::counting(Violation::query(), $this->now())->groupBy('person_id')->havingRaw('sum(points) >= ?', [$suspendAt])
            ->selectRaw('person_id, sum(points) AS points')->toBase()->get() as $row) {
            /** @var object{person_id: int|string, points: int|string} $row */
            $points[(int) $row->person_id] = (int) $row->points;
        }

        return $points;
    }

    /**
     * The newest counting violation of each of some people, by when it happened, in one statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, Violation> Each by its person's row key.
     */
    public function newestCountingOf(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $found = [];
        $query = self::counting(Violation::query(), $this->now())->whereIn('person_id', $personKeys)
            ->orderBy('person_id')->orderByDesc('occurred_at')->orderByDesc('id');
        foreach ($query->get() as $violation) {
            $found[$violation->person_id] ??= $violation;
        }

        return $found;
    }

    /**
     * A query held to the violations that count at a moment: the one SQL rule of {@see countsAt()}.
     *
     * @param  Builder<Violation>  $query  The query.
     * @param  \DateTimeInterface  $at  The moment.
     * @return Builder<Violation>
     */
    public static function counting(Builder $query, \DateTimeInterface $at): Builder
    {
        $moment = CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT);

        return $query->whereNull('violations.withdrawn_at')->where('violations.occurred_at', '<=', $moment)
            ->whereRaw(self::COUNTS_UNTIL.' > ?::timestamptz', [$moment]);
    }

    /**
     * Record a violation on a person. The caller has its actor set, and has refused a retired type, a moment
     * later than now, the caller's own record and a place outside their reach.
     *
     * @param  Person  $person  Whose it is.
     * @param  ViolationType  $type  Its type, not retired.
     * @param  \DateTimeInterface  $occurredAt  When it happened.
     * @param  ViolationText  $text  What happened, the words for the person, what follows and the links; what follows left out takes the type's usual consequence.
     * @param  ViolationPlace  $place  Where it happened.
     * @param  ActedBy  $by  Who records it.
     */
    public function record(Person $person, ViolationType $type, \DateTimeInterface $occurredAt, ViolationText $text, ViolationPlace $place, ActedBy $by): Violation
    {
        return $this->connections->connection()->transaction(function () use ($person, $type, $occurredAt, $text, $place, $by): Violation {
            Person::query()->whereKey($person->id)->lockForUpdate()->first();
            $before = $this->tallyOf($person)->threshold();
            $violation = new Violation([
                'person_id' => $person->id,
                'violation_type_id' => $type->id,
                'points' => $type->points,
                'counts_for_days' => $type->counts_for_days,
                'person_is_told' => $type->person_is_told,
                'occurred_at' => CarbonImmutable::instance($occurredAt)->utc(),
                'happened' => $text->happened,
                'words_for_person' => self::orNull($text->wordsForPerson),
                'consequence' => $text->consequence === null ? $type->usual_consequence : self::orNull($text->consequence),
                'area_id' => $place->area?->id,
                'tool_id' => $place->tool?->id,
                'links' => $text->links ?? [],
                ...$this->keyColumns->columns($by, 'violations', 'recorded'),
                'recorded_at' => $this->now(),
            ]);
            $violation->save();
            $this->hooks->announce(HookName::ViolationRecorded, ['violationId' => $violation->public_id, 'personId' => $person->public_id, 'violationTypeId' => $type->public_id]);
            $after = $this->tallyOf($person)->threshold();
            if (self::rank($after) > self::rank($before)) {
                $this->hooks->announce(HookName::ViolationThresholdReached, ['violationId' => $violation->public_id, 'personId' => $person->public_id, 'threshold' => $after->value]);
            }
            if ($violation->person_is_told) {
                $this->jobs->dispatch(new SendViolationNotice($violation->public_id, SendViolationNotice::RECORDED));
            }
            $this->log->info('Violation recorded', ['violationId' => $violation->public_id, 'personId' => $person->public_id]);

            return $violation;
        });
    }

    /**
     * Change what an admin wrote about a violation and where it happened, and nothing else.
     *
     * @param  Violation  $violation  The violation; it is given the stored values after the change.
     * @param  ViolationText  $text  The texts and links sent; each left out is unchanged.
     * @param  ?ViolationPlace  $place  The place sent; null where it is unchanged.
     * @return Violation|Refusal A refusal with code `violationWithdrawn` for a withdrawn violation, which stays as it is.
     */
    public function change(Violation $violation, ViolationText $text, ?ViolationPlace $place): Violation|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($violation, $text, $place): Violation|Refusal {
            $stored = Violation::query()->whereKey($violation->id)->lockForUpdate()->firstOrFail();
            if ($stored->withdrawn_at !== null) {
                return self::withdrawnRefusal();
            }
            if ($text->happened !== null) {
                $stored->happened = $text->happened;
            }
            if ($text->wordsForPerson !== null) {
                $stored->words_for_person = self::orNull($text->wordsForPerson);
            }
            if ($text->consequence !== null) {
                $stored->consequence = self::orNull($text->consequence);
            }
            if ($text->links !== null) {
                $stored->links = $text->links;
            }
            if ($place !== null) {
                $stored->area_id = $place->area?->id;
                $stored->tool_id = $place->tool?->id;
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $violation->setRawAttributes($stored->getAttributes(), true);

            return $violation;
        });
    }

    /**
     * Withdraw a violation with a reason: it counts for nothing from now, stays on the record, and is never
     * changed again. Its person is told where its type told them.
     *
     * @param  Violation  $violation  The violation; it is given the stored values after the change.
     * @param  string  $reason  Why.
     * @param  ActedBy  $by  Who withdraws it.
     * @return Violation|Refusal A refusal with code `violationWithdrawn` for one withdrawn already.
     */
    public function withdraw(Violation $violation, string $reason, ActedBy $by): Violation|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($violation, $reason, $by): Violation|Refusal {
            Person::query()->whereKey($violation->person_id)->lockForUpdate()->first();
            $stored = Violation::query()->whereKey($violation->id)->lockForUpdate()->firstOrFail();
            if ($stored->withdrawn_at !== null) {
                return self::withdrawnRefusal();
            }
            $stored->fill(['withdrawn_at' => $this->now(), ...$this->keyColumns->columns($by, 'violations', 'withdrawn'), 'withdraw_reason' => $reason]);
            $stored->save();
            $violation->setRawAttributes($stored->getAttributes(), true);
            $person = Person::query()->whereKey($stored->person_id)->firstOrFail();
            $this->hooks->announce(HookName::ViolationWithdrawn, ['violationId' => $stored->public_id, 'personId' => $person->public_id]);
            if ($stored->person_is_told) {
                $this->jobs->dispatch(new SendViolationNotice($stored->public_id, SendViolationNotice::WITHDRAWN));
            }
            $this->log->info('Violation withdrawn', ['violationId' => $stored->public_id]);

            return $violation;
        });
    }

    /**
     * Record the board's review of a counting violation, once.
     *
     * @param  Violation  $violation  The violation; it is given the stored values after the change.
     * @param  string  $words  The board's words.
     * @param  ActedBy  $by  Who records it.
     * @return Violation|Refusal A refusal with code `violationWithdrawn` for a withdrawn violation,
     *                           `alreadyReviewed` for one that carries a review, or `violationNotCounting`
     *                           for one whose days have run.
     */
    public function review(Violation $violation, string $words, ActedBy $by): Violation|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($violation, $words, $by): Violation|Refusal {
            $stored = Violation::query()->whereKey($violation->id)->lockForUpdate()->firstOrFail();
            if ($stored->withdrawn_at !== null) {
                return self::withdrawnRefusal();
            }
            if ($stored->reviewed_at !== null) {
                return new Refusal(RefusalCode::AlreadyReviewed, 'This violation has a review already.', 'The violation carries a review, and one review is recorded on a violation.');
            }
            if (! self::countsAt($stored, $this->now())) {
                return new Refusal(RefusalCode::ViolationNotCounting, 'This violation no longer counts, so it takes no review.', 'The violation\'s days have run, and a review is recorded only on one that counts.');
            }
            $stored->fill(['reviewed_at' => $this->now(), ...$this->keyColumns->columns($by, 'violations', 'reviewed'), 'review' => $words]);
            $stored->save();
            $violation->setRawAttributes($stored->getAttributes(), true);
            $person = Person::query()->whereKey($stored->person_id)->firstOrFail();
            $this->hooks->announce(HookName::ViolationReviewed, ['violationId' => $stored->public_id, 'personId' => $person->public_id]);

            return $violation;
        });
    }

    /**
     * A violation by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Violation
    {
        return Violation::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of a person's violations, the newest that happened first; only those the person is told of
     * where `toldOnly`, and only those under some areas where a limit reaches them alone.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @param  bool  $toldOnly  Only those whose type told the person.
     * @param  ?list<int>  $areaKeys  Only those whose place is under these areas; null for every one.
     * @return Page<Violation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageOfPerson(Person $person, PageRequest $page, bool $toldOnly, ?array $areaKeys): Page|Refusal
    {
        $query = Violation::query()->where('violations.person_id', $person->id)->orderByDesc('violations.occurred_at')->orderByDesc('violations.id');
        if ($toldOnly) {
            $query->where('violations.person_is_told', true);
        }
        if ($areaKeys !== null) {
            self::underAreas($query, $areaKeys);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<Violation>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The list's filters, the records they name found by their public ids: a filter that names a record on no
     * record leaves the list empty.
     *
     * @param  ?string  $personId  Only this person's.
     * @param  ?string  $typeId  Only of this type.
     * @param  list<ViolationStatus>  $statuses  Only those in one of these statuses now.
     * @param  bool  $atThreshold  Only those of people at a threshold.
     * @param  ?\DateTimeImmutable  $occurredFrom  Only those that happened at or after this.
     * @param  ?\DateTimeImmutable  $occurredBefore  Only those that happened before this.
     * @param  ?string  $areaId  Only those that name this area.
     * @param  ?string  $toolId  Only those that name this tool.
     */
    public function filters(?string $personId, ?string $typeId, array $statuses, bool $atThreshold, ?\DateTimeImmutable $occurredFrom, ?\DateTimeImmutable $occurredBefore, ?string $areaId, ?string $toolId): ViolationFilters
    {
        $key = static function (?string $publicId, string $table): ?int {
            if ($publicId === null) {
                return null;
            }
            $found = match ($table) {
                'people' => Person::query()->where('public_id', $publicId)->value('id'),
                'violation_types' => ViolationType::query()->where('public_id', $publicId)->value('id'),
                'areas' => Area::query()->where('public_id', $publicId)->value('id'),
                default => Tool::query()->where('public_id', $publicId)->value('id'),
            };

            return $found === null ? 0 : (int) $found;
        };
        $keys = [$key($personId, 'people'), $key($typeId, 'violation_types'), $key($areaId, 'areas'), $key($toolId, 'tools')];

        return new ViolationFilters($keys[0], $keys[1], $statuses, $atThreshold, $occurredFrom, $occurredBefore, $keys[2], $keys[3], in_array(0, $keys, true));
    }

    /**
     * One page of the list of every violation the caller reaches, the newest that happened first.
     *
     * @param  ViolationFilters  $filters  The filters.
     * @param  ?list<int>  $areaKeys  Only those whose place is under these areas; null for every one.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Violation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(ViolationFilters $filters, ?array $areaKeys, PageRequest $page): Page|Refusal
    {
        if ($filters->nothing) {
            return Page::empty($page);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery($filters, $areaKeys);

        /** @var Page<Violation>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A violation's place in the list as {@see Page()} gives it, from the same query.
     *
     * @param  ViolationFilters  $filters  The filters.
     * @param  ?list<int>  $areaKeys  Only those whose place is under these areas; null for every one.
     * @param  Violation  $violation  The violation.
     * @return Neighbors<Violation>
     */
    public function neighbors(ViolationFilters $filters, ?array $areaKeys, Violation $violation): Neighbors
    {
        if ($filters->nothing) {
            return Neighbors::none();
        }

        /** @var Builder<Model> $stepped The pager takes any model's query. */
        $stepped = $this->listQuery($filters, $areaKeys);

        /** @var Neighbors<Violation> */
        return $this->pager->neighbors($stepped, $violation);
    }

    /**
     * The names of some people, as a list's neighbors name them, in one read.
     *
     * @param  list<int>  $personKeys  Their row keys.
     * @return array<int, string> Each name by its person's row key.
     */
    public function personNames(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $names = [];
        foreach (Person::query()->whereKey(array_values(array_unique($personKeys)))->get(['id', 'display_name']) as $person) {
            $names[$person->id] = $person->display_name;
        }

        return $names;
    }

    /**
     * Move each violation that names the person a merge merges away to the person kept, through the audit path
     * (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (Violation::personColumns() as $column) {
            foreach (Violation::query()->where($column, $merge->from->id)->orderBy('id')->get() as $violation) {
                $violation->setAttribute($column, $merge->to->id);
                $violation->save();
            }
        }
    }

    /**
     * The list's query: the newest that happened first, under the filters and the caller's reach.
     *
     * @param  ViolationFilters  $filters  The filters.
     * @param  ?list<int>  $areaKeys  Only those whose place is under these areas; null for every one.
     * @return Builder<Violation>
     */
    private function listQuery(ViolationFilters $filters, ?array $areaKeys): Builder
    {
        $query = Violation::query()->orderByDesc('violations.occurred_at')->orderByDesc('violations.id');
        $now = $this->now();
        if ($filters->personKey !== null) {
            $query->where('violations.person_id', $filters->personKey);
        }
        if ($filters->typeKey !== null) {
            $query->where('violations.violation_type_id', $filters->typeKey);
        }
        if ($filters->areaKey !== null) {
            $query->where('violations.area_id', $filters->areaKey);
        }
        if ($filters->toolKey !== null) {
            $query->where('violations.tool_id', $filters->toolKey);
        }
        if ($filters->occurredFrom !== null) {
            $query->where('violations.occurred_at', '>=', CarbonImmutable::instance($filters->occurredFrom)->utc()->format(self::MOMENT_FORMAT));
        }
        if ($filters->occurredBefore !== null) {
            $query->where('violations.occurred_at', '<', CarbonImmutable::instance($filters->occurredBefore)->utc()->format(self::MOMENT_FORMAT));
        }
        if ($filters->statuses !== []) {
            $moment = $now->format(self::MOMENT_FORMAT);
            $query->where(static function (Builder $any) use ($filters, $moment, $now): void {
                foreach ($filters->statuses as $status) {
                    $any->orWhere(static function (Builder $one) use ($status, $moment, $now): void {
                        match ($status) {
                            ViolationStatus::Counting => self::counting($one, $now),
                            ViolationStatus::Expired => $one->whereNull('violations.withdrawn_at')->whereRaw(self::COUNTS_UNTIL.' <= ?::timestamptz', [$moment]),
                            ViolationStatus::Withdrawn => $one->whereNotNull('violations.withdrawn_at'),
                        };
                    });
                }
            });
        }
        if ($filters->atThreshold && $areaKeys !== null) {
            // A person's tally reads every violation of theirs, so a caller limited to an area is given none by it.
            $query->whereRaw('false');
        } elseif ($filters->atThreshold) {
            [$suspendAt] = $this->thresholds();
            $query->whereIn('violations.person_id', self::counting(Violation::query(), $now)->groupBy('person_id')->havingRaw('sum(points) >= ?', [$suspendAt])->select('person_id'));
        }
        if ($areaKeys !== null) {
            self::underAreas($query, $areaKeys);
        }

        return $query;
    }

    /**
     * A query held to the violations whose place is under some areas: an area among them, or a tool that
     * belongs to one. One that names no place is under none (VIO-9).
     *
     * @param  Builder<Violation>  $query  The query.
     * @param  list<int>  $areaKeys  The areas' row keys, every area inside each included.
     */
    private static function underAreas(Builder $query, array $areaKeys): void
    {
        if ($areaKeys === []) {
            $query->whereRaw('false');

            return;
        }
        $query->where(static function (Builder $under) use ($areaKeys): void {
            $under->whereIn('violations.area_id', $areaKeys)
                ->orWhereIn('violations.tool_id', static function (\Illuminate\Database\Query\Builder $tools) use ($areaKeys): void {
                    $tools->select('id')->from('tools')->whereIn('area_id', $areaKeys);
                });
        });
    }

    /**
     * How far a threshold reaches, so a rise is told from no change.
     *
     * @param  ViolationThreshold  $threshold  The threshold.
     */
    private static function rank(ViolationThreshold $threshold): int
    {
        return match ($threshold) {
            ViolationThreshold::None => 0,
            ViolationThreshold::Suspend => 1,
            ViolationThreshold::End => 2,
        };
    }

    /**
     * A text kept as it was sent, or null for one empty.
     *
     * @param  ?string  $text  The text.
     */
    private static function orNull(?string $text): ?string
    {
        return $text === null || $text === '' ? null : $text;
    }

    /**
     * The refusal of a change to a withdrawn violation.
     */
    private static function withdrawnRefusal(): Refusal
    {
        return new Refusal(RefusalCode::ViolationWithdrawn, 'This violation is withdrawn, so it can\'t be changed.', 'The violation was withdrawn, and a withdrawn violation is not changed.');
    }
}
