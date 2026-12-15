<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\SettingsReader;
use App\Enums\NoShows\NoShowAppealStatus;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Support\NoShows\NoShowAppealState;
use App\Support\NoShows\NoShowSettings;

/**
 * Where no-shows stand for an appeal (docs/design.md EVT-22), worked out and never stored (P6). Appeals of
 * a session's no-shows close at the start of the organization's day that the setting's days plus one after
 * the day its attendance was submitted. An appeal is declined where an admin declined it; granted where
 * its no-show was excused, or the block it called for was ended early, at or after the appeal was made;
 * withdrawn where its no-show stopped counting otherwise; and pending else, so an excuse cleared makes it
 * pending again. Some no-shows are read together in a fixed number of statements, whatever their number.
 */
final readonly class NoShowAppealStatusService
{
    /** How the last day to appeal is written for a person. */
    private const string DAY_FORMAT = 'l, F j';

    /**
     * @param  SettingsReader  $settings  The days to appeal.
     * @param  SessionDays  $days  The organization's days.
     * @param  NoShowAppealsTable  $table  Whether the appeals' records are there yet.
     */
    public function __construct(
        private SettingsReader $settings,
        private SessionDays $days,
        private NoShowAppealsTable $table,
    ) {}

    /**
     * Where some registrations that are no-shows stand.
     *
     * @param  array<int, Registration>  $registrations  The registrations, by row key.
     * @param  array<int, bool>  $counts  Whether each counts now, by the registration's row key; one left out does not.
     * @return array<int, NoShowAppealState> By the registration's row key.
     */
    public function of(array $registrations, array $counts): array
    {
        if ($registrations === []) {
            return [];
        }
        if (! $this->table->isThere()) {
            return array_map(static fn (): NoShowAppealState => new NoShowAppealState(null, null, null, null), $registrations);
        }
        $submitted = [];
        foreach (Session::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $registrations))))->get(['id', 'attendance_submitted_at'])->all() as $session) {
            $submitted[$session->id] = $session->attendance_submitted_at;
        }
        /** @var array<int, NoShowAppeal> $appeals */
        $appeals = NoShowAppeal::query()->whereIn('registration_id', array_keys($registrations))->get()->keyBy('registration_id')->all();
        $ended = $appeals === [] ? [] : self::endedEarly(array_keys($appeals));
        $standings = [];
        foreach ($registrations as $key => $registration) {
            $at = $submitted[$registration->session_id] ?? null;
            $closesAt = $at === null ? null : $this->closesAfter($at);
            $appeal = $appeals[$key] ?? null;
            $standings[$key] = new NoShowAppealState(
                $closesAt,
                $closesAt === null ? null : $this->lastDayBefore($closesAt),
                $appeal,
                $appeal === null ? null : self::statusOf($appeal, $registration, $counts[$key] ?? false, $ended[$key] ?? null),
            );
        }

        return $standings;
    }

    /**
     * When appeals of a session's no-shows close, given when its attendance was submitted.
     *
     * @param  \DateTimeInterface  $submittedAt  When its attendance was submitted.
     */
    public function closesAfter(\DateTimeInterface $submittedAt): \DateTimeImmutable
    {
        return $this->days->startOf(SessionDays::daysAfter($this->days->dayOf($submittedAt), $this->settings->integer(NoShowSettings::APPEAL_DAYS) + 1));
    }

    /**
     * The last day to appeal, written for a person ("Friday, December 18"), given when appeals close.
     *
     * @param  \DateTimeImmutable  $closesAt  When appeals close: the start of a day where the organization is.
     */
    public function lastDayBefore(\DateTimeImmutable $closesAt): string
    {
        return $this->days->local($this->days->startOf(SessionDays::daysAfter($this->days->dayOf($closesAt), -1)))->format(self::DAY_FORMAT);
    }

    /**
     * The status of an appeal.
     *
     * @param  NoShowAppeal  $appeal  The appeal.
     * @param  Registration  $registration  Its no-show, as stored now.
     * @param  bool  $counts  Whether its no-show counts now.
     * @param  ?RegistrationBlock  $endedEarly  The block its no-show called for, where an admin ended it early; null for none.
     */
    public static function statusOf(NoShowAppeal $appeal, Registration $registration, bool $counts, ?RegistrationBlock $endedEarly): NoShowAppealStatus
    {
        $made = $appeal->created_at;
        $excused = $registration->no_show_excused_at !== null && $registration->no_show_excused_at >= $made;
        $ended = $endedEarly?->ends_at !== null && $endedEarly->ends_at >= $made;

        return NoShowAppealStatus::of($appeal->declined_at !== null, $excused || $ended, $counts);
    }

    /**
     * The block each of some registrations called for that an admin ended early, in one statement.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, RegistrationBlock> By the registration's row key; one with none is left out.
     */
    public static function endedEarly(array $registrationKeys): array
    {
        /** @var array<int, RegistrationBlock> */
        return RegistrationBlock::query()->whereIn('registration_id', $registrationKeys)->whereNotNull('end_reason')->get()->keyBy('registration_id')->all();
    }
}
