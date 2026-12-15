<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\InstructorPay\ProgramPayArrangement;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\InstructorPay\PayArrangements;
use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Sessions\ProgramDetails;
use App\Support\System\SystemSettings;

/**
 * How the sample programs pay their instructors (docs/design.md INS-2, INS-3): every program a flat fee for
 * the class, as the organization pays today, set through the part's own service as an admin sets it. The
 * program of the past session whose attendance the attendance chapter submits ({@see AttendanceSamples}),
 * which the time entries chapter gives its instructor's times ({@see TimeEntrySamples}), is paid by the
 * hour by the hours really taught instead, so a timed session is there to be seen. It runs before the
 * attendance chapter, so that class keeps its program's arrangement as its attendance is submitted. A program
 * that has an arrangement already is left as it is, so a second load adds nothing.
 */
final readonly class PayArrangementSamples implements SampleChapter
{
    /** The roster number of the sample member who teaches the class whose attendance is submitted. */
    private const int TEACHER = 0;

    /** The flat fee for a class, in minor units. */
    private const int FLAT_FEE = 5000;

    /** The amount for each hour taught, in minor units. */
    private const int HOURLY = 2500;

    /**
     * @param  PayArrangements  $arrangements  Sets each program's arrangement.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  AttendanceSamples  $attendance  The class whose attendance is to be submitted.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private SettingsReader $settings,
        private AttendanceSamples $attendance,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'payArrangements';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'how each program pays its instructors';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Set each program that has no arrangement yet: by the hour for the program of the class whose
     * attendance is submitted, a flat fee for every other.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When the service refuses one.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $keys = array_values(array_map(static fn (ProgramDetails $details): int => $details->key, $context->programs));
        if ($keys === []) {
            return 0;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $timed = $this->timedProgram($context, $keys);
        $set = array_map(intval(...), (new ProgramPayArrangement)->newQuery()->whereIn('program_id', $keys)->pluck('program_id')->all());
        $made = 0;
        foreach ((new Program)->newQuery()->whereKey($keys)->orderBy('id')->get()->all() as $program) {
            if (in_array($program->id, $set, true)) {
                continue;
            }
            $terms = $program->id === $timed
                ? new PayTerms(PayArrangementType::Hourly, new Money(self::HOURLY, $currency), hours: PaidHours::Taught)
                : new PayTerms(PayArrangementType::Flat, new Money(self::FLAT_FEE, $currency));
            $done = $this->arrangements->setForProgram($program, $terms);
            if ($done instanceof Refusal) {
                throw new \LogicException("The program {$program->name} was not given its pay arrangement: {$done->devMessage}");
            }
            $made++;
        }

        return $made;
    }

    /**
     * The program of the latest class of the set whose attendance is submitted and which the sample
     * teacher teaches, or else of the class whose attendance the attendance chapter is to submit; null
     * where there is neither.
     *
     * @param  SampleContext  $context  The load.
     * @param  list<int>  $keys  The set's programs' row keys.
     */
    private function timedProgram(SampleContext $context, array $keys): ?int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return null;
        }
        $taught = (new SessionInstructor)->newQuery()->where('person_id', $teacher->id)->select('session_id');
        $session = (new Session)->newQuery()->whereIn('id', $taught)->whereIn('program_id', $keys)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();

        $program = $session instanceof Session ? $session->program_id : $this->attendance->classToTake($context)?->program_id;

        return in_array($program, $keys, true) ? $program : null;
    }
}
