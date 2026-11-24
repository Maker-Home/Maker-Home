<?php

declare(strict_types=1);

namespace App\Services\Reports\Security;

use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\GivenRoleStatus;
use App\Enums\Permissions\UnmetNeedReason;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Resources\Certifications\CertificationHolding as HoldingAnswer;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\MailingLists\MailingList;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationStandings;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Permissions\GivenRoleView;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\PermissionGiving;
use App\Support\Permissions\UnmetNeed;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Every admin with their roles and their certifications, now (docs/design.md PRM-7, PRM-8, CERT-4, REP-4):
 * each holding of a role that
 * counts now, oldest first, then each holding in date that a certification its role needs stops, oldest
 * first, as the list of roles given gives them and by its code ({@see RoleGrantService::page()}): the
 * person, the role, what it is limited to (an area, a course or a mailing list, by its name now),
 * whether it counts, the certifications it needs that do not count for the person and since when, the
 * first day it stops counting where a certification it needs is due for renewal now and the ones that
 * stop on that day (Stops on, Training due), when it was given, when it ends, and when the role last
 * allowed the person something, so that powers nobody uses can be taken back, stopped ones are seen and
 * those due to stop are seen before they do. Whether a holding counts, what it lacks and when it stops
 * are the list's answer, each holding's needs ({@see GivenRoleView::$needs}), never worked out here. It
 * is read as things stand, so it takes no day ({@see ReportPeriodType::Now}).
 *
 * After the roles come the holdings of certifications that carry a permission and count now, as the list
 * of holdings gives them and in its order, by the holder's name ({@see CertificationHoldings::listQuery()},
 * kept to those that carry permissions): the person, the certification, where what it carries is given
 * (an area or the courses it is the instructor certification of, by their names now), the day it was
 * first granted, the last day it counts, and when what it carries last allowed the person something.
 * Whether a holding counts, what it carries, its last day and its last use are the holdings' answers
 * ({@see CertificationAnswers::holdingAnswers()}), and where it gives is what the certification gives
 * ({@see CertificationSources::givingsOfEach()}); none is worked out here. A column, Source, tells a role's
 * row from a certification's. A certification that carries nothing is in no row. A certification's row is
 * given only to a reader who holds the permission that views holdings for every record, as the list of
 * holdings gives every holding only to them ({@see RowPermissionReport}). Each batch of holdings is read
 * in the same statements, however many.
 *
 * A row is about the person who holds the role and tells their name and their roles, so it holds personal
 * data: a person whose name the caller may not see is in no row, stopped or counting, and the engine
 * asks it of each. The list
 * names every holder, so the report is run only by a caller who holds the permission that views roles
 * for every record ({@see WholeReport}), as the list asks. It stores nothing.
 */
final readonly class AdminRolesReport implements RowPermissionReport, WholeReport
{
    /** How many holdings are read at once. */
    private const int BATCH = PageRequest::MAXIMUM_LIMIT;

    /**
     * @param  RoleGrantService  $grants  The holdings that count now and those stopped by training, with their roles, holders, needs and last use.
     * @param  MembershipDays  $days  The day of each moment.
     * @param  CertificationHoldings  $holdings  The list of holdings' own query.
     * @param  CertificationStandings  $standings  The condition of a holding that counts.
     * @param  CertificationSources  $sources  Which certifications carry permissions, and where each gives them.
     * @param  CertificationAnswers  $answers  Each holding as the list answers it: whether it counts, what it carries, its last day and its last use.
     */
    public function __construct(
        private RoleGrantService $grants,
        private MembershipDays $days,
        private CertificationHoldings $holdings,
        private CertificationStandings $standings,
        private CertificationSources $sources,
        private CertificationAnswers $answers,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'adminRoles';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Admins, their roles and their certifications';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every role given that counts now, and every one stopped by training, with the person, what it is limited to, the training it needs, the day a role due to stop stops unless its training is renewed, when it was given and ends, and when it was last used; then every certification held that gives a permission and counts now, with the person, where it gives it, when it was granted, the last day it counts and when it was last used.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Person', 'Who holds the role or the certification, by their display name. A role that has ended, or that is not in use, is not listed, nor is a certification that gives no permission or no longer counts.'),
            new ReportNumber('Source', 'What gives the person their permissions on the row: Role or Certification.'),
            new ReportNumber('Role', 'The role, by its name now; empty on a certification\'s row.'),
            new ReportNumber('Certification', 'The certification, by its name now; empty on a role\'s row. A certification\'s row is shown to a reader who sees every certification held.'),
            new ReportNumber('Limited to', 'What the role is limited to: an area, a course or a mailing list; for a certification, where it gives its permissions: the area it is managed from or the courses it is the instructor certification of; empty for one given everywhere.'),
            new ReportNumber('Area', 'The area the role or the certification is limited to, by its name now, for a reader who sees areas.'),
            new ReportNumber('Course', 'The course the role is limited to, or the courses the certification is limited to, by their names now, for a reader who sees courses.'),
            new ReportNumber('Mailing list', 'The mailing list the role is limited to, by its name now, for a reader who sees mailing lists.'),
            new ReportNumber('Status', 'Whether the role gives the person anything now: Counts, or Stopped by training, where a certification the role needs does not count for them. A role that carries the global admin permission keeps working and counts. A certification listed always counts.'),
            new ReportNumber('Training needed', 'The certifications the role needs that do not count for the person now, by name, each with why: expired, lapsed, revoked, never held or deleted; empty where none is missing.'),
            new ReportNumber('Stopped on', 'The first day one of those stopped counting, in the organization\'s time zone; empty where the person never held it, or it is deleted.'),
            new ReportNumber('Stops on', 'The first day a certification the role needs, due for renewal now, stops counting for the person, in the organization\'s time zone, unless it is renewed; empty where none is due. Due for renewal is the window in which the warning before expiry is sent.'),
            new ReportNumber('Training due', 'The certifications the role needs that stop counting on that day, by name; empty where none is due.'),
            new ReportNumber('Given on', 'The day the role was given, or the certification first granted, in the organization\'s time zone.'),
            new ReportNumber('Ends on', 'The day the role ends by itself, where it was given for a time, or the last day the certification counts unless it is renewed; empty otherwise.'),
            new ReportNumber('Last used', 'The day the role, or a permission the certification gives, last allowed the person something; empty where it never has.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the person's name, and the rest of the class of roles, as the lists give them.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('source', 'Source', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('role', 'Role', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('certification', 'Certification', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('limitedTo', 'Limited to', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('area', 'Area', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::AccessAreaView),
            new ReportColumn('course', 'Course', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::EventsCourseView),
            new ReportColumn('mailingList', 'Mailing list', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::MessagesMailingListView),
            new ReportColumn('status', 'Status', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('training', 'Training needed', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('stoppedOn', 'Stopped on', ReportColumnType::Date, VisibilityClass::Roles),
            new ReportColumn('stopsOn', 'Stops on', ReportColumnType::Date, VisibilityClass::Roles),
            new ReportColumn('trainingDue', 'Training due', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('givenOn', 'Given on', ReportColumnType::Date, VisibilityClass::Roles),
            new ReportColumn('endsOn', 'Ends on', ReportColumnType::Date, VisibilityClass::Roles),
            new ReportColumn('lastUsed', 'Last used', ReportColumnType::Date, VisibilityClass::Roles),
        ];
    }

    /**
     * It reads things as they are now.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Now;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that views roles.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemRoleView];
    }

    /**
     * A certification's row asks the permission that views holdings, as the list of holdings asks it.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView];
    }

    /**
     * It holds the personal data of everyone who holds a role or a certification that carries a permission.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells its person's name by being there.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * It is never run for a past day.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * One row for each holding of a role that counts now, oldest first, then one for each stopped by
     * training, oldest first, then one for each holding of a certification that carries a permission and
     * counts now, in the list of holdings' order, read in batches; the limit holds across all three.
     *
     * @param  ReportQuery  $query  The moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     *
     * @throws \LogicException Where the list refuses the cursor it gave.
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ([GivenRoleStatus::Counting, GivenRoleStatus::Stopped] as $status) {
            $cursor = null;
            do {
                $page = $this->grants->page(new PageRequest($cursor, self::BATCH), status: $status);
                if ($page instanceof Refusal) {
                    throw new \LogicException('The list of roles given refused the cursor it gave.');
                }
                $names = self::limitNames($page->items);
                foreach ($page->items as $view) {
                    $rows[] = $this->rowOf($view, $names);
                    if (count($rows) > $limit) {
                        return $rows;
                    }
                }
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        }

        return $this->certificationRows($rows, $limit);
    }

    /**
     * The rows of the holdings of certifications that carry a permission and count now, after the rows
     * given, read a batch at a time through the list of holdings' own query, each batch answered as the
     * list answers it. The answers asked here are the same for every caller: whether a holding counts,
     * what it carries, its last day and its last use, so they are asked for nobody.
     *
     * @param  list<ReportRowValues>  $rows  The rows of the roles.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    private function certificationRows(array $rows, int $limit): array
    {
        $today = $this->days->today();
        [$counting, $bindings] = $this->standings->countingCondition($today);
        $query = $this->holdings->listQuery(null, null, null, $today, null, $this->sources->carriesCondition())->whereRaw($counting, $bindings);
        foreach ($query->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<CertificationHolding> $batch */
            $batch = array_values($chunk->all());
            $answers = $this->answers->holdingAnswers($batch, Caller::nobody());
            $certifications = [];
            foreach ($batch as $holding) {
                $certifications[$holding->certification_id] = $holding->certification;
            }
            $limits = self::limitsOf($this->sources->givingsOfEach(array_values($certifications)));
            $names = self::namesOf(array_merge([], ...array_values($limits)));
            foreach ($batch as $index => $holding) {
                $answer = $answers[$index];
                if ($answer->carries === [] || ! $answer->state->counts()) {
                    continue;
                }
                $rows[] = $this->certificationRowOf($answer, $limits[$holding->certification_id] ?? [], $names);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The row of one holding of a certification.
     *
     * @param  HoldingAnswer  $answer  The holding as the list answers it.
     * @param  list<HoldingLimit>  $limits  Where its certification gives what it carries; none for everywhere.
     * @param  array<string, array<string, string>>  $names  The names of the records the batch's certifications are limited to ({@see namesOf()}).
     */
    private function certificationRowOf(HoldingAnswer $answer, array $limits, array $names): ReportRowValues
    {
        $limitedTo = $limits === [] ? null : $limits[0]->type;
        $named = static function (HoldingLimitType $type) use ($limits, $names): ?string {
            $found = [];
            foreach ($limits as $limit) {
                $name = $limit->type === $type ? $names[$type->value][$limit->recordId] ?? null : null;
                if ($name !== null) {
                    $found[] = $name;
                }
            }

            return $found === [] ? null : implode(', ', $found);
        };

        return new ReportRowValues($answer->person->id, [
            'person' => $answer->person->name,
            'source' => 'Certification',
            'role' => null,
            'certification' => $answer->certification->name,
            'limitedTo' => self::limitWords($limitedTo),
            'area' => $named(HoldingLimitType::Area),
            'course' => $named(HoldingLimitType::Course),
            'mailingList' => null,
            'status' => 'Counts',
            'training' => null,
            'stoppedOn' => null,
            'stopsOn' => null,
            'trainingDue' => null,
            'givenOn' => $this->days->dayOf($answer->createdAt),
            'endsOn' => $answer->validUntil,
            'lastUsed' => $answer->lastUsedAt === null ? null : $this->days->dayOf($answer->lastUsedAt),
        ], shownWith: Permission::CertificationsCertificationHoldingView);
    }

    /**
     * Where each certification gives what it carries: the limits its givings are given under, each once,
     * none for one given everywhere.
     *
     * @param  array<int, list<PermissionGiving>>  $givings  What each certification gives, by its row key.
     * @return array<int, list<HoldingLimit>> By the certification's row key.
     */
    private static function limitsOf(array $givings): array
    {
        $limits = [];
        foreach ($givings as $certificationKey => $given) {
            $each = [];
            foreach ($given as $giving) {
                if ($giving->limit === null) {
                    $each = [];
                    break;
                }
                $each[$giving->limit->key()] = $giving->limit;
            }
            $limits[$certificationKey] = array_values($each);
        }

        return $limits;
    }

    /**
     * What a holding is limited to, in the words a person reads; none for everywhere.
     *
     * @param  ?HoldingLimitType  $type  The type of what it is limited to.
     */
    private static function limitWords(?HoldingLimitType $type): ?string
    {
        return match ($type) {
            null => null,
            HoldingLimitType::Area => 'Area',
            HoldingLimitType::Course => 'Course',
            HoldingLimitType::MailingList => 'Mailing list',
        };
    }

    /**
     * The row of one holding.
     *
     * @param  GivenRoleView  $view  The holding, with its needs as the list answers them.
     * @param  array<string, array<string, string>>  $names  The names of the records the batch's holdings are limited to ({@see limitNames()}).
     */
    private function rowOf(GivenRoleView $view, array $names): ReportRowValues
    {
        $limitOf = $view->grant->limit();
        $limitedTo = $limitOf instanceof HoldingLimit ? $limitOf->type : null;
        $name = $limitOf instanceof HoldingLimit ? $names[$limitOf->type->value][$limitOf->recordId] ?? null : null;
        $unmet = $view->needs === null ? [] : $view->needs->unmet;
        $due = $view->needs === null ? [] : $view->needs->stopsOnCertifications;
        $days = array_values(array_filter(array_map(static fn (UnmetNeed $need): ?string => $need->since, $unmet), static fn (?string $day): bool => $day !== null));

        return new ReportRowValues($view->person->publicId(), [
            'person' => $view->person->display_name,
            'source' => 'Role',
            'role' => $view->role->name,
            'certification' => null,
            'limitedTo' => self::limitWords($limitedTo),
            'area' => $limitedTo === HoldingLimitType::Area ? $name : null,
            'course' => $limitedTo === HoldingLimitType::Course ? $name : null,
            'mailingList' => $limitedTo === HoldingLimitType::MailingList ? $name : null,
            'status' => $view->needs?->status === GivenRoleStatus::Stopped ? 'Stopped by training' : 'Counts',
            'training' => $unmet === [] ? null : implode(', ', array_map(static fn (UnmetNeed $need): string => $need->certification->name.' ('.self::reasonWords($need->reason).')', $unmet)),
            'stoppedOn' => $days === [] ? null : min($days),
            'stopsOn' => $view->needs?->stopsOn,
            'trainingDue' => $due === [] ? null : implode(', ', array_map(static fn (Certification $certification): string => $certification->name, $due)),
            'givenOn' => $this->days->dayOf($view->grant->created_at),
            'endsOn' => $view->grant->ends_at === null ? null : $this->days->dayOf($view->grant->ends_at),
            'lastUsed' => $view->lastUsedAt === null ? null : $this->days->dayOf($view->lastUsedAt),
        ]);
    }

    /**
     * Why a needed certification does not count, in the words a person reads.
     *
     * @param  UnmetNeedReason  $reason  The reason the list answers.
     */
    private static function reasonWords(UnmetNeedReason $reason): string
    {
        return match ($reason) {
            UnmetNeedReason::Expired => 'expired',
            UnmetNeedReason::Lapsed => 'lapsed',
            UnmetNeedReason::Revoked => 'revoked',
            UnmetNeedReason::NeverHeld => 'never held',
            UnmetNeedReason::Deleted => 'deleted',
        };
    }

    /**
     * The names of the records some holdings of roles are limited to, read once for each type.
     *
     * @param  list<GivenRoleView>  $views  The holdings.
     * @return array<string, array<string, string>> Each record's name by its public id, by the type's value.
     */
    private static function limitNames(array $views): array
    {
        $limits = [];
        foreach ($views as $view) {
            $limit = $view->grant->limit();
            if ($limit instanceof HoldingLimit) {
                $limits[] = $limit;
            }
        }

        return self::namesOf($limits);
    }

    /**
     * The names of the records some limits name, read once for each type.
     *
     * @param  list<HoldingLimit>  $limits  The limits.
     * @return array<string, array<string, string>> Each record's name by its public id, by the type's value.
     */
    private static function namesOf(array $limits): array
    {
        $ids = [];
        foreach ($limits as $limit) {
            $ids[$limit->type->value][$limit->recordId] = true;
        }
        $names = [];
        foreach ($ids as $type => $publicIds) {
            $model = match (HoldingLimitType::from($type)) {
                HoldingLimitType::Area => new Area,
                HoldingLimitType::Course => new Course,
                HoldingLimitType::MailingList => new MailingList,
            };
            $names[$type] = $model->newQuery()->whereIn('public_id', array_keys($publicIds))->pluck('name', 'public_id')->map(static fn (mixed $name): string => (string) $name)->all();
        }

        return $names;
    }
}
