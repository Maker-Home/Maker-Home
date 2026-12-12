<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Violations\ViolationActivity;
use App\Models\People\Person;
use App\Models\Violations\Violation;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use Illuminate\Database\Eloquent\Builder;

/**
 * The person's violations as lines of their activity (docs/design.md VIO-7, ADM-2): each violation recorded,
 * at the moment it was recorded, and each withdrawn, at the moment it was withdrawn, with its type's name. Shown
 * with the permission that reads violations, and to no relationship.
 */
final readonly class ViolationActivitySource implements ActivitySource
{
    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Violation;
    }

    /**
     * The permission that shows its lines: reading violations.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersViolationView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function isReauthenticationRequired(): bool
    {
        return false;
    }

    /**
     * The person's recordings and withdrawals, counted in two statements.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount(self::recorded($person)) + CursorPager::cappedCount(self::withdrawn($person));
    }

    /**
     * The person's recordings and withdrawals that the bound lets through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        $recorded = self::recorded($person)->select(['violations.*', 'violation_types.public_id as type_public_id', 'violation_types.name as type_name']);
        $bound->keep($recorded, 'violations.recorded_at', 'violations.public_id');
        $withdrawn = self::withdrawn($person)->select(['violations.*', 'violation_types.public_id as type_public_id', 'violation_types.name as type_name']);
        $bound->keep($withdrawn, 'violations.withdrawn_at', 'violations.public_id');
        $lines = [];
        foreach ($bound->ordered($recorded, 'violations.recorded_at', 'violations.public_id')->limit($limit)->get() as $violation) {
            $lines[] = new ActivityLine(ViolationActivity::Recorded, $violation->recorded_at->toDateTimeImmutable(), $violation->publicId(), self::getDetails($violation));
        }
        foreach ($bound->ordered($withdrawn, 'violations.withdrawn_at', 'violations.public_id')->limit($limit)->get() as $violation) {
            $lines[] = new ActivityLine(ViolationActivity::Withdrawn, ($violation->withdrawn_at ?? throw new \LogicException('A withdrawal has its moment.'))->toDateTimeImmutable(), $violation->publicId(), self::getDetails($violation));
        }
        usort($lines, static fn (ActivityLine $one, ActivityLine $other): int => $bound->compare($one->at, $one->recordId->value, $other->at, $other->recordId->value));

        return array_slice($lines, 0, $limit);
    }

    /**
     * The person's violations, each with its type joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<Violation>
     */
    private static function recorded(Person $person): Builder
    {
        return Violation::query()->join('violation_types', 'violation_types.id', '=', 'violations.violation_type_id')->where('violations.person_id', $person->id);
    }

    /**
     * The person's withdrawn violations, each with its type joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<Violation>
     */
    private static function withdrawn(Person $person): Builder
    {
        return self::recorded($person)->whereNotNull('violations.withdrawn_at');
    }

    /**
     * The facts of a line: the type, by id and name.
     *
     * @param  Violation  $violation  The violation, with its type's id and name selected.
     * @return array<string, string>
     */
    private static function getDetails(Violation $violation): array
    {
        return ['violationTypeId' => (string) $violation->getAttribute('type_public_id'), 'violationType' => (string) $violation->getAttribute('type_name')];
    }
}
