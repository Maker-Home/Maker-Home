<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;
use App\Support\Violations\ViolationTypeFields;

/**
 * The sample violation types and a few violations (docs/design.md VIO-1, OPS-38):
 * Safety violation, Unsafe tool use, Left a mess, Harassment and Damage to equipment, each counting for a year;
 * one member at the suspension threshold, who is on the board's task list; one whose violation was withdrawn;
 * and one whose violation at a shop carries the board's review. Each recorded by the sample admin.
 */
final readonly class ViolationSamples
{
    /** The types: name, points, whether the person is told, what usually follows, and what it covers. */
    private const array TYPES = [
        ['Safety violation', 2, true, 'Retake the tool\'s safety training before using it again.', 'A rule of a tool\'s safe use broken: eye protection, guards, loose clothing.'],
        ['Unsafe tool use', 2, true, 'A word with the area\'s steward, and the tool\'s checkout again.', 'A tool used beyond what its certification allows, or in a way that put someone at risk.'],
        ['Left a mess', 1, true, null, 'A bench, a tool or a room left uncleaned after use.'],
        ['Harassment', 3, true, 'A conversation with a board member.', 'Conduct the code of conduct names as harassment.'],
        ['Damage to equipment', 2, false, 'Report it to the area\'s steward.', 'A tool or a fixture damaged by misuse.'],
    ];

    /** The days a sample type's violation counts. */
    private const int DAYS = 365;

    /**
     * The violations, in roster order of the people: the type, how many days ago, what happened, the words for
     * the person, and what was done after, `withdraw`, `review` or `none`.
     */
    private const array RECORDED = [
        [0, 'Left a mess', 20, 'Left the laser cutter\'s bed full of scraps and the lid open.', 'Please empty the laser cutter\'s bed after a job.', 'none'],
        [0, 'Left a mess', 5, 'Left sawdust and offcuts across the wood shop bench overnight.', 'Please sweep the bench after a session.', 'none'],
        [1, 'Unsafe tool use', 40, 'Used the laser cutter on a PVC sheet.', 'PVC is not cut on the laser: it gives off chlorine gas.', 'withdraw'],
        [2, 'Safety violation', 60, 'Worked at the lathe without eye protection.', 'Please wear eye protection at the lathe.', 'review'],
    ];

    /**
     * @param  ViolationTypes  $types  Makes the types.
     * @param  Violations  $violations  Records the violations.
     * @param  ViolationAuthorization  $authorization  The area the shop's violation names.
     * @param  SampleClock  $clock  A clock of its own, moved a second on before a withdrawal or a review so its moment is its own, and given back after.
     */
    public function __construct(
        private ViolationTypes $types,
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private SampleClock $clock,
    ) {}

    /**
     * Make the types and the violations where they are not.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made.
     */
    public function made(SampleContext $context): int
    {
        $made = 0;
        $types = [];
        foreach (self::TYPES as [$name, $points, $told, $usual, $description]) {
            $type = $this->types->named($name);
            if ($type === null) {
                $type = self::accepted($this->types->create($name, $points, self::DAYS, new ViolationTypeFields(description: $description, personIsTold: $told, usualConsequence: $usual)));
                $made++;
            }
            $types[$name] = $type;
        }
        $safety = $types['Safety violation'] ?? throw new \LogicException('The safety type is made above.');
        if ($this->types->inUse($safety)) {
            return $made;
        }

        return $made + $this->violationsMade($context, $types);
    }

    /**
     * The violations, each on one of the first people of the roster but the sample admin.
     *
     * @param  SampleContext  $context  The load.
     * @param  array<string, ViolationType>  $types  The types, by name.
     */
    private function violationsMade(SampleContext $context, array $types): int
    {
        $admin = $context->admin();
        $by = ActedBy::person($admin);
        $numbers = array_keys($context->people);
        sort($numbers);
        $people = array_values(array_filter(array_map(static fn (int $number): Person => $context->people[$number], $numbers), static fn (Person $person): bool => $person->id !== $admin->id && ! $person->isMerged()));
        // Past the affiliations' holders, so the two sets of samples fall on different people.
        $people = array_slice($people, 3);
        $firstArea = array_values($context->areas)[0] ?? null;
        $shop = $firstArea === null ? null : $this->authorization->area($firstArea->id);
        $made = 0;
        try {
            $made = $this->recorded($context, $people, $types, $shop, $by);
        } finally {
            $this->clock->release();
        }

        return $made;
    }

    /**
     * Record the violations and what followed each.
     *
     * @param  SampleContext  $context  The load.
     * @param  list<Person>  $people  The people, in roster order.
     * @param  array<string, ViolationType>  $types  The types, by name.
     * @param  ?Area  $shop  The area the reviewed one names; null for none.
     * @param  ActedBy  $by  Who records them.
     */
    private function recorded(SampleContext $context, array $people, array $types, ?Area $shop, ActedBy $by): int
    {
        $made = 0;
        foreach (self::RECORDED as [$place, $typeName, $daysAgo, $happened, $words, $after]) {
            $person = $people[$place] ?? null;
            if ($person === null) {
                break;
            }
            $where = $after === 'review' && $shop !== null ? new ViolationPlace(area: $shop) : new ViolationPlace;
            $violation = $this->violations->record($person, $types[$typeName], $context->now->modify('-'.$daysAgo.' days'), new ViolationText($happened, $words), $where, $by);
            $made++;
            $this->afterward($violation, $after, $by);
        }

        return $made;
    }

    /**
     * What was done after a violation was recorded.
     *
     * @param  Violation  $violation  The violation.
     * @param  string  $after  `withdraw`, `review` or `none`.
     * @param  ActedBy  $by  Who did it.
     */
    private function afterward(Violation $violation, string $after, ActedBy $by): void
    {
        if ($after !== 'none') {
            // A withdrawal or a review a second after the recording, so the person's activity orders the two lines.
            $this->clock->atLeast($this->violations->now()->addSecond()->toDateTimeImmutable());
        }
        if ($after === 'withdraw') {
            self::accepted($this->violations->withdraw($violation, 'The sheet was acrylic; the steward checked the offcut.', $by));
        } elseif ($after === 'review') {
            self::accepted($this->violations->review($violation, 'Spoke with the member at the lathe; no further act.', $by));
        }
    }

    /**
     * An answer that is not a refusal.
     *
     * @template T
     *
     * @param  T|Refusal  $result  The answer.
     * @return T
     *
     * @throws \LogicException For a refusal, which a sample never meets.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }

        return $result;
    }
}
