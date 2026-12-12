<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\People\PersonAges;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Enums\Violations\ViolationThreshold;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Violations\Violation;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\ViolationReviewDetails;
use App\Support\Violations\ViolationTally;

/**
 * The board's task list Violations to review (docs/design.md VIO-5, QUE-2, QUE-3): a person whose points from
 * counting violations are at or over a threshold, as a task about their newest counting violation, since it
 * was recorded. It leaves by itself when the fact changes: their points fall below both thresholds, by expiry
 * or withdrawal; their newest counting violation carries a review; they are suspended after it, for the
 * suspension threshold; or a membership of theirs that an admin ended has ended, on or after the day the violation was recorded, at either threshold. A later violation that keeps
 * them at or over a threshold is a new task. Nothing is stored to say a person is on the list (P6).
 */
final readonly class ViolationsTaskList implements TaskListReader
{
    /**
     * @param  Violations  $violations  The points and the newest counting violations.
     * @param  ViolationTypes  $types  The newest violations' types.
     * @param  PersonAges  $ages  Today, in the organization's days.
     */
    public function __construct(private Violations $violations, private ViolationTypes $types, private PersonAges $ages) {}

    /**
     * Every task now.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(null);
    }

    /**
     * How many tasks there are now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->getDetails(null));
    }

    /**
     * The task about one violation, while it is a person's newest counting one and they are on the list.
     *
     * @param  PublicId  $recordId  The violation's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails($recordId)[0] ?? null;
    }

    /**
     * The tasks, in a fixed number of statements: the people at a threshold with their points, their newest
     * counting violations with their types, and the suspensions and ended memberships that may answer them.
     *
     * @param  ?PublicId  $only  Only the task about this violation; null for every one.
     * @return list<TaskDetails>
     */
    private function getDetails(?PublicId $only): array
    {
        $points = $this->violations->peopleAtThreshold();
        if ($points === []) {
            return [];
        }
        [$suspendAt, $endAt] = $this->violations->thresholds();
        $newest = $this->violations->newestCountingOf(array_keys($points));
        if ($only !== null) {
            $newest = array_filter($newest, static fn (Violation $violation): bool => $violation->public_id === $only->value);
        }
        $open = array_filter($newest, static fn (Violation $violation): bool => $violation->reviewed_at === null);
        if ($open === []) {
            return [];
        }
        $keys = array_keys($open);
        $suspended = [];
        foreach (Suspension::query()->whereIn('person_id', $keys)->get(['person_id', 'created_at']) as $suspension) {
            $suspended[$suspension->person_id][] = $suspension->created_at;
        }
        $today = $this->ages->today();
        $ended = [];
        // A membership an admin ended has ended once its last day is past, and ends on the day after it; one ended
        // from a later day removes nothing until then.
        foreach (Membership::query()->whereIn('person_id', $keys)->whereNotNull('end_reason')->whereNotNull('ends_on')->where('ends_on', '<', $today->format('Y-m-d'))->get(['person_id', 'ends_on']) as $membership) {
            $ended[$membership->person_id][] = (new \DateTimeImmutable(substr((string) $membership->ends_on, 0, 10)))->modify('+1 day')->format('Y-m-d');
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey($keys)->get()->keyBy('id')->all();
        $types = $this->types->byKeys(array_values(array_map(static fn (Violation $violation): int => $violation->violation_type_id, $open)));
        $details = [];
        foreach ($open as $personKey => $violation) {
            $person = $people[$personKey] ?? null;
            if ($person === null || $person->isMerged()) {
                continue;
            }
            $after = static fn (array $moments): bool => array_filter($moments, static fn (\DateTimeInterface $at): bool => $at >= $violation->recorded_at) !== [];
            $recordedOn = $violation->recorded_at->setTimezone($today->getTimezone())->format('Y-m-d');
            if (array_filter($ended[$personKey] ?? [], static fn (string $endDay): bool => $endDay >= $recordedOn) !== []) {
                continue;
            }
            $threshold = ViolationTally::reached($points[$personKey], $suspendAt, $endAt);
            if ($threshold === ViolationThreshold::Suspend && $after($suspended[$personKey] ?? [])) {
                continue;
            }
            $type = $types[$violation->violation_type_id] ?? null;
            $review = $type === null ? null : new ViolationReviewDetails($points[$personKey], $threshold, $type->publicId(), $type->name, $violation->occurred_at->toDateTimeImmutable());
            $details[] = new TaskDetails(TaskRecordType::Violation, $violation->publicId(), $person, $violation->recorded_at->toDateTimeImmutable(), violationReview: $review);
        }

        return $details;
    }
}
