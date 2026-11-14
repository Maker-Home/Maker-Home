<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodKind;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of people, declared as a report (docs/design.md REP-3, ADM-1), so it can be saved as a view,
 * exported and sent on a schedule: everyone on file on a day, with where each stood at that day's end.
 * It needs the permission that lists people, and holds personal data.
 */
final readonly class PeopleListReport implements ReportDefinition
{
    /** What a person stands as who has no membership. */
    public const string NO_STANDING = 'none';

    /**
     * @param  MembershipStandings  $standings  Where a person stood at a moment.
     * @param  MembershipDays  $days  The day a record was made.
     */
    public function __construct(
        private MembershipStandings $standings,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'peopleList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'People';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Everyone on file on a day, with where each stood at the end of it.';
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
            new ReportNumber('On file', 'A person is on file from the day their record was made. A record merged into another is not on file; the person it was merged into is.'),
            new ReportNumber('Standing', 'Where the person stood at the end of the day, or now for today, from the memberships that covered them then and any suspension: the best of them, or none where nothing covered them.'),
        ];
    }

    /**
     * It may be kept to one standing.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('standing', 'Only the people who stood so, or none for those with no membership.', [...array_map(static fn (Standing $standing): string => $standing->value, Standing::cases()), self::NO_STANDING])];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('name', 'Name', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('dateOfBirth', 'Date of birth', ReportColumnType::Date, VisibilityClass::Age),
            new ReportColumn('standing', 'Standing', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('onFileSince', 'On file since', ReportColumnType::Date, VisibilityClass::Admin),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodKind
    {
        return ReportPeriodKind::Day;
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
     * The permission that lists people.
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MembersPersonList;
    }

    /**
     * It holds personal data.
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
     * The people on file at the query's moment, by name.
     *
     * @param  ReportQuery  $query  The day, and the standing to keep to.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $only = $query->parameter('standing');
        $rows = [];
        $people = Person::query()->whereNull('merged_into_person_id')->where('created_at', '<=', $query->atText())->orderBy('name')->orderBy('id');
        foreach ($people->lazy(500) as $person) {
            $standing = $this->standings->personAt($person, $query->at)->standing->value ?? self::NO_STANDING;
            if ($only !== null && $standing !== $only) {
                continue;
            }
            $rows[] = new ReportRowValues($person->publicId(), [
                'name' => $person->name,
                'dateOfBirth' => $person->date_of_birth,
                'standing' => $standing,
                'onFileSince' => $this->days->dayOf($person->created_at),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }
}
