<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\EventMeeting;
use App\Support\Events\EventsSettings;
use App\Support\Refusal;

/**
 * The one rule of how early a meeting is begun (docs/design.md EVT-9, INS-2): a check-in at it and an
 * instructor's Start class are taken without a word from the organization's number of minutes before it
 * starts. Earlier than that, the call is refused `tooEarly`, with the meeting's day and time and the
 * moment from which it is taken (`opensAt`), and taken
 * once it is sent again with `allowEarly`; or, where the organization refuses an early one outright, it is
 * refused whatever it carries, with the moment from which it is taken. What ends them later is the
 * caller's own rule.
 */
final readonly class EarlyStarts
{
    /** How a day is written in the words. */
    private const string DAY_WORDS = 'l, F j';

    /** How a time is written in the words. */
    private const string TIME_WORDS = 'g:i a';

    /**
     * @param  SettingsReader  $settings  The minutes, and whether an early one is refused outright.
     * @param  EventDays  $days  The moment now, and the organization's clock.
     */
    public function __construct(
        private SettingsReader $settings,
        private EventDays $days,
    ) {}

    /**
     * Why a check-in at a meeting is not taken now for how early it is; null where it is.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @return ?Refusal A refusal: `tooEarly`; `registrationNotValid` where an early one is refused outright.
     */
    public function checkInRefusal(EventMeeting $meeting, bool $allowEarly): ?Refusal
    {
        return $this->refusal($meeting, $allowEarly, 'Check in anyway?', RefusalCode::RegistrationNotValid, 'You can\'t check people in until %s.');
    }

    /**
     * Why Start class at a meeting is not taken now for how early it is; null where it is.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @return ?Refusal A refusal: `tooEarly`; `notTeachingTime` where an early one is refused outright.
     */
    public function startRefusal(EventMeeting $meeting, bool $allowEarly): ?Refusal
    {
        return $this->refusal($meeting, $allowEarly, 'Start it anyway?', RefusalCode::NotTeachingTime, 'You can\'t start this class until %s.');
    }

    /**
     * The moment from which a meeting is begun without a word: its start less the organization's minutes.
     *
     * @param  EventMeeting  $meeting  The meeting.
     */
    public function takenFrom(EventMeeting $meeting): \DateTimeImmutable
    {
        $minutes = max(1, $this->settings->integer(EventsSettings::EARLY_CHECK_IN_MINUTES));

        return \DateTimeImmutable::createFromInterface($meeting->starts_at)->modify('-'.$minutes.' minutes');
    }

    /**
     * The refusal of a meeting begun too early; null where it is not.
     *
     * @param  EventMeeting  $meeting  The meeting.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @param  string  $question  What the warning asks.
     * @param  RefusalCode  $plain  The code of the refusal where an early one is refused outright.
     * @param  string  $until  The words of that refusal, with the moment it is taken from in place of `%s`.
     */
    private function refusal(EventMeeting $meeting, bool $allowEarly, string $question, RefusalCode $plain, string $until): ?Refusal
    {
        $from = $this->takenFrom($meeting);
        if ($this->days->now() >= $from) {
            return null;
        }
        if ($this->settings->boolean(EventsSettings::EARLY_CHECK_IN_REFUSED)) {
            $local = $this->days->local($from);
            $words = sprintf($until, $local->format(self::TIME_WORDS).' on '.$local->format(self::DAY_WORDS));

            return new Refusal($plain, $words, 'The meeting starts later than the organization\'s minutes from now, and an early one is refused.');
        }
        if ($allowEarly) {
            return null;
        }
        $start = $this->days->local($meeting->starts_at);

        return new Refusal(
            RefusalCode::TooEarly,
            'This class starts '.$start->format(self::DAY_WORDS).' at '.$start->format(self::TIME_WORDS).'. '.$question,
            'The meeting starts later than the organization\'s minutes from now. Send allowEarly to take it anyway, or send it again from opensAt.',
            opensAt: $from,
        );
    }
}
