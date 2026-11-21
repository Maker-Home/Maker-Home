<?php

declare(strict_types=1);

namespace App\Services\Reports\Security;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\GivenRoleStatus;
use App\Enums\Permissions\UnmetNeedReason;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\MailingLists\MailingList;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Permissions\GivenRoleView;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\UnmetNeed;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Every admin with their roles, now (docs/design.md PRM-7, PRM-8, REP-4): each holding of a role that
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
 * A row is about the person who holds the role and tells their name and their roles, so it holds personal
 * data: a person whose name the caller may not see is in no row, stopped or counting, and the engine
 * asks it of each. The list
 * names every holder, so the report is run only by a caller who holds the permission that views roles
 * for every record ({@see WholeReport}), as the list asks. It stores nothing.
 */
final readonly class AdminRolesReport implements WholeReport
{
    /** How many holdings are read at once. */
    private const int BATCH = PageRequest::MAXIMUM_LIMIT;

    /**
     * @param  RoleGrantService  $grants  The holdings that count now and those stopped by training, with their roles, holders, needs and last use.
     * @param  MembershipDays  $days  The day of each moment.
     */
    public function __construct(
        private RoleGrantService $grants,
        private MembershipDays $days,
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
        return 'Admins and their roles';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every role given that counts now, and every one stopped by training, with the person, what it is limited to, the training it needs, the day a role due to stop stops unless its training is renewed, when it was given and ends, and when it was last used.';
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
            new ReportNumber('Person', 'Who holds the role, by their display name. A role that has ended, or that is not in use, is not listed.'),
            new ReportNumber('Role', 'The role, by its name now.'),
            new ReportNumber('Limited to', 'What the role is limited to: an area, a course or a mailing list; empty for a role given everywhere.'),
            new ReportNumber('Area', 'The area the role is limited to, by its name now, for a reader who sees areas.'),
            new ReportNumber('Course', 'The course the role is limited to, by its name now, for a reader who sees courses.'),
            new ReportNumber('Mailing list', 'The mailing list the role is limited to, by its name now, for a reader who sees mailing lists.'),
            new ReportNumber('Status', 'Whether the role gives the person anything now: Counts, or Stopped by training, where a certification the role needs does not count for them. A role that carries the global admin permission keeps working and counts.'),
            new ReportNumber('Training needed', 'The certifications the role needs that do not count for the person now, by name, each with why: expired, lapsed, revoked, never held or deleted; empty where none is missing.'),
            new ReportNumber('Stopped on', 'The first day one of those stopped counting, in the organization\'s time zone; empty where the person never held it, or it is deleted.'),
            new ReportNumber('Stops on', 'The first day a certification the role needs, due for renewal now, stops counting for the person, in the organization\'s time zone, unless it is renewed; empty where none is due. Due for renewal is the window in which the warning before expiry is sent.'),
            new ReportNumber('Training due', 'The certifications the role needs that stop counting on that day, by name; empty where none is due.'),
            new ReportNumber('Given on', 'The day the role was given, in the organization\'s time zone.'),
            new ReportNumber('Ends on', 'The day the role ends by itself, where it was given for a time; empty otherwise.'),
            new ReportNumber('Last used', 'The day the role last allowed the person something; empty where it never has.'),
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
     * Its columns: the person's name, and the rest of the class of roles, as the list gives them.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('role', 'Role', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('limitedTo', 'Limited to', ReportColumnType::Text, VisibilityClass::Roles),
            new ReportColumn('area', 'Area', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::AccessAreaView),
            new ReportColumn('course', 'Course', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::EventsCourseView),
            new ReportColumn('mailingList', 'Mailing list', ReportColumnType::Text, VisibilityClass::Roles, shownWith: Permission::MessagesListView),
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
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::SystemRoleView;
    }

    /**
     * It holds the personal data of everyone who holds a role.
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
     * One row for each holding that counts now, oldest first, then one for each stopped by training,
     * oldest first, read in batches; the limit holds across both.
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

        return $rows;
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
            'role' => $view->role->name,
            'limitedTo' => match ($limitedTo) {
                null => null,
                HoldingLimitType::Area => 'Area',
                HoldingLimitType::Course => 'Course',
                HoldingLimitType::MailingList => 'Mailing list',
            },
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
     * The names of the records some holdings are limited to, read once for each type.
     *
     * @param  list<GivenRoleView>  $views  The holdings.
     * @return array<string, array<string, string>> Each record's name by its public id, by the type's value.
     */
    private static function limitNames(array $views): array
    {
        $ids = [];
        foreach ($views as $view) {
            $limit = $view->grant->limit();
            if ($limit instanceof HoldingLimit) {
                $ids[$limit->type->value][$limit->recordId] = true;
            }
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
