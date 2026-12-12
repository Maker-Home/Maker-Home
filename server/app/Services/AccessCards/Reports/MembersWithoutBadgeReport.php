<?php

declare(strict_types=1);

namespace App\Services\AccessCards\Reports;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\WholeReport;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Access\AccessRecord;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * The members who have never used the badge, for a day (docs/design.md ACC-22, ACC-13, MEM-6, REP-4):
 * each person in good standing or in grace at the day's end, as {@see MembershipStatuses} answers it,
 * with no allowed entry by badge up to then, and the day of their last allowed entry by access card, or
 * none. It shows the organization who would be shut out if the card were retired.
 *
 * It holds personal data: each row names its person, and the engine gives a row only to a caller who may
 * see that person. Its rows are worked out from entries at every tool and area, so it is run only by a
 * caller who holds the record's permission for every record ({@see WholeReport}): a steward who holds it
 * for some areas alone is refused, never given a list that would read as everyone having used the badge.
 * The people are read a batch at a time by name, each batch with whether they used the badge and their
 * last entry by card in the same statement, through the record's index on its person, and their
 * standings derived together, so a run costs a few reads for each batch and not for each person. It
 * stores nothing.
 */
final readonly class MembersWithoutBadgeReport implements PeopleRows, WholeReport
{
    /** How many people are read and have their standing derived together. */
    private const int BATCH = 500;

    /** The standings that count as a member's. */
    private const array MEMBER_STATUSES = [MembershipStatus::Good, MembershipStatus::Grace];

    /**
     * @param  MembershipStatuses  $statuses  Where a person stood at a moment.
     * @param  MembershipDays  $days  The day of an entry.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'membersWithoutBadge';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Members who have never used the badge';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each member in good standing or in grace on a day who had never entered with the badge by the end of it, with the day they last entered with an access card.';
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
            new ReportNumber('Member', 'A person who stood in good standing or in grace at the end of the day, or now for today, from the memberships that covered them then and any suspension. A suspended person is not one.'),
            new ReportNumber('Never used the badge', 'No check allowed with the person\'s badge by the end of the day, at any reader. A refused check is not an entry.'),
            new ReportNumber('Last entry by access card', 'The day of the person\'s last check allowed with an access card by the end of the day, at any reader; empty where there was none.'),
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
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('lastCardEntry', 'Last entry by access card', ReportColumnType::Date),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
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
     * The permission that reads the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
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
     * A row tells that its person was a member on the day, which is of the account.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
    }

    /**
     * A past day tells only the standing then, which a row tells already.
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
     * The members at the query's moment with no allowed entry by badge by then, by name, a batch of
     * people at a time.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $at = $query->atText();
        $people = Person::query()->select('people.*')
            ->selectSub(self::entries(AccessCredentialType::AccessCard, $at)->selectRaw('max(access_records.checked_at)'), 'last_card_entry')
            ->whereNull('people.merged_into_person_id')
            ->whereNotExists(self::entries(AccessCredentialType::Badge, $at)->selectRaw('1')->getQuery())
            ->withCasts(['last_card_entry' => 'immutable_datetime'])
            ->orderBy('people.display_name')->orderBy('people.id');
        $rows = [];
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $statuses = $this->statuses->getStatusesAt($batch, $query->at);
            foreach ($batch as $person) {
                if (! in_array($statuses[$person->id] ?? null, self::MEMBER_STATUSES, true)) {
                    continue;
                }
                $last = $person->getAttribute('last_card_entry');
                $rows[] = new ReportRowValues($person->publicId(), [
                    'displayName' => $person->display_name,
                    'lastCardEntry' => $last instanceof \DateTimeInterface ? $this->days->dayOf($last) : null,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The allowed entries of the row's person by one type of credential, up to a moment, made with start:
     * an ask entered nothing.
     *
     * @param  AccessCredentialType  $type  The type.
     * @param  string  $at  The moment, as a database compares it.
     * @return Builder<AccessRecord>
     */
    private static function entries(AccessCredentialType $type, string $at): Builder
    {
        return AccessRecord::query()
            ->whereColumn('access_records.person_id', 'people.id')
            ->where('access_records.allowed', true)
            ->where('access_records.action', AccessAction::Start->value)
            ->where('access_records.credential_type', $type->value)
            ->where('access_records.checked_at', '<=', $at);
    }
}
