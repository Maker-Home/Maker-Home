<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Programs\InstructorEditableField;
use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramEditableFields;
use App\Services\Programs\Programs;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use App\Support\Programs\EditableFieldItem;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SessionDetails;
use App\Support\System\SystemSettings;

/**
 * The third chapter of the sample set: the programs, each with its description, prices, length, seats
 * and age lines. A program is found by its name among those in use, or among the programs the set's sessions
 * already name, which a retired one is; one that is not there is made, with the roster type and the roster
 * scope the set gives it, or the standard roster seen by those registered. A program the set retires is retired once the walk is past its last session.
 */
final readonly class ProgramSamples implements SampleChapter
{
    /** The roster type of each program that does not take the standard roster, by its key in {@see SampleSetWords::PROGRAMS}. */
    private const array ROSTER_TYPES = ['newMemberOrientation' => 'onboarding'];

    /**
     * The roster scope of each program whose instructors see more than the people registered for their
     * classes, by its key in {@see SampleSetWords::PROGRAMS}: the orientation's see every member who has
     * not completed it (EVT-1).
     *
     * @var array<string, RosterScope>
     */
    private const array ROSTER_SCOPES = ['newMemberOrientation' => RosterScope::NotCompleted];

    /**
     * The fields of a person each program lets its instructors set for its students, by its key in
     * {@see SampleSetWords::PROGRAMS}: the orientation's take the private photo and confirm the date of
     * birth and the emergency contact (EVT-1).
     *
     * @var array<string, list<InstructorEditableField>>
     */
    private const array EDITABLE_FIELDS = ['newMemberOrientation' => [InstructorEditableField::PrivatePhoto, InstructorEditableField::DateOfBirth, InstructorEditableField::EmergencyContact]];

    /**
     * @param  Programs  $programs  The programs.
     * @param  SampleSessionsFound  $found  The set's sessions there already.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  ProgramEditableFields  $editable  The fields each program lets its instructors set.
     */
    public function __construct(
        private Programs $programs,
        private SampleSessionsFound $found,
        private SettingsReader $settings,
        private ProgramEditableFields $editable,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'programs';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'programs';
    }

    /**
     * Find or make every program.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the programs refuse one.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $named = [];
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->programs->page($page)) as $program) {
            if (in_array($program->name, array_column(SampleSetWords::PROGRAMS, 0), true)) {
                $named[] = $program->id;
            }
        }
        foreach ($this->found->byTitle($context->categories) as $sessions) {
            foreach ($sessions as $found) {
                $named[] = $found['event']->program_id;
            }
        }
        $byName = [];
        foreach ($this->programs->getByKeys(array_values(array_unique($named))) as $details) {
            $byName[$details->name] ??= $details;
        }
        $made = 0;
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach (SampleSetWords::PROGRAMS as $key => [$name, $description, $member, $nonmember, $materials, $minutes, $seats, $lines]) {
            if (isset($byName[$name])) {
                $context->programs[$key] = $byName[$name];
                $this->listEditable($key, $this->programs->record($byName[$name]->id));

                continue;
            }
            $levels = self::levelsOf(SampleSetWords::PROGRAM_LEVELS[$key] ?? [[null, null, $member, $nonmember, $materials, null]], $currency);
            $program = $this->programs->create(new NewProgram(
                $name,
                $description,
                $levels,
                $minutes * 60,
                // A program whose levels have numbers limits its seats by them alone.
                SessionDetails::limitedByLevels($levels) ? null : $seats,
                array_map(static fn (int $from, string $line): array => ['fromAge' => $from, 'line' => AgeLine::from($line)], array_keys($lines), $lines),
                ProgramType::ClassProgram,
                ...self::rulesOf($context, $key),
                rosterType: self::ROSTER_TYPES[$key] ?? RosterTypes::STANDARD,
                rosterScope: self::ROSTER_SCOPES[$key] ?? RosterScope::Registered,
            ));
            if ($program instanceof Refusal) {
                throw new \LogicException("The sample program {$name} was refused: {$program->devMessage}");
            }
            $context->programs[$key] = $this->programs->find($program->public_id) ?? throw new \LogicException('A program made is found.');
            $this->listEditable($key, $program);
            $made++;
        }

        return $made;
    }

    /**
     * Give a program the fields the set lets its instructors set, where it lists none yet, so a program an
     * admin changed keeps its own list and a second load writes nothing.
     *
     * @param  string  $key  The program's key in {@see SampleSetWords::PROGRAMS}.
     * @param  ?Program  $program  The program; null where it is not found.
     */
    private function listEditable(string $key, ?Program $program): void
    {
        $fields = self::EDITABLE_FIELDS[$key] ?? [];
        if ($fields === [] || $program === null || ($this->editable->getListsByProgram([$program->id])[$program->id] ?? []) !== []) {
            return;
        }
        $this->editable->set($program, array_map(static fn (InstructorEditableField $field): array => [new EditableFieldItem($field), null], $fields));
    }

    /**
     * Who can come to a program and its categories, as the set states them on
     * the rows of its classes: the first row that names it.
     *
     * @param  SampleContext  $context  The load, with its categories.
     * @param  string  $key  The program's key.
     * @return array{audience: ProgramAudience, categoryIds: list<string>}
     */
    private static function rulesOf(SampleContext $context, string $key): array
    {
        foreach (SampleSetWords::SESSIONS as $row) {
            if (($row['program'] ?? null) === $key) {
                $category = $context->categories[(string) $row['category']] ?? null;

                return [
                    'audience' => ProgramAudience::from((string) ($row['audience'] ?? 'everyone')),
                    'categoryIds' => $category === null ? [] : [$category->id],
                ];
            }
        }

        return ['audience' => ProgramAudience::Everyone, 'categoryIds' => []];
    }

    /**
     * Retire each program the set retires once its last session is over, where it is in use.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        foreach (SampleSetWords::PROGRAMS as $key => $program) {
            $details = $context->programs[$key] ?? null;
            if ($program[8] !== true || $details === null || $details->retired) {
                continue;
            }
            $last = null;
            foreach ($context->planned as $row => $sessions) {
                if ((SampleSetWords::SESSIONS[$row]['program'] ?? null) === $key && $sessions !== []) {
                    $end = $sessions[count($sessions) - 1]->end();
                    $last = $last === null || $end > $last ? $end : $last;
                }
            }
            if ($last === null || $last >= $context->now) {
                continue;
            }
            $actions[] = new SampleAction($last->modify('+1 day'), $this->key(), function () use ($details): int {
                $record = $this->programs->record($details->id) ?? throw new \LogicException('A sample program is on record.');
                $this->programs->retire($record);

                return 0;
            });
        }

        return $actions;
    }

    /**
     * An amount in a currency, or none.
     *
     * @param  ?int  $amount  Minor units; null for none.
     * @param  string  $currency  The currency.
     */
    private static function money(?int $amount, string $currency): ?Money
    {
        return $amount === null ? null : new Money($amount, $currency);
    }

    /**
     * The pricing levels of a row: each its name, description, prices, materials fee and number.
     *
     * @param  list<array{0: ?string, 1: ?string, 2: int, 3: ?int, 4: ?int, 5: ?int}>  $levels  The levels.
     * @param  string  $currency  The organization's currency.
     * @return list<PricingLevelInput>
     */
    public static function levelsOf(array $levels, string $currency): array
    {
        return array_map(static fn (array $level): PricingLevelInput => new PricingLevelInput(null, $level[0], $level[1], new Money($level[2], $currency), self::money($level[3], $currency), self::money($level[4], $currency), $level[5]), $levels);
    }

    /**
     * The chapter adds nothing later.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }
}
