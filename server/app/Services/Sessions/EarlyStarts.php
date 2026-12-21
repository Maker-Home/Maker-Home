<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Sessions\Session;
use App\Support\Refusal;
use App\Support\Sessions\SessionSettings;

/**
 * The one rule of how early a session is begun (docs/design.md EVT-9, INS-2): a check-in at it and an
 * instructor's Start session are taken without a word from the organization's number of minutes before it
 * starts. Earlier than that, the call is refused `tooEarly`, with the session's day and time and the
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
     * @param  SessionDays  $days  The moment now, and the organization's clock.
     */
    public function __construct(
        private SettingsReader $settings,
        private SessionDays $days,
    ) {}

    /**
     * Why a check-in at a session is not taken now for how early it is; null where it is.
     *
     * @param  Session  $session  The session.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @return ?Refusal A refusal: `tooEarly`; `registrationNotValid` where an early one is refused outright.
     */
    public function checkInRefusal(Session $session, bool $allowEarly): ?Refusal
    {
        return $this->refusal($session, $allowEarly, 'Check in anyway?', RefusalCode::RegistrationNotValid, 'You can\'t check people in until %s.');
    }

    /**
     * Why Start session is not taken now for how early it is; null where it is.
     *
     * @param  Session  $session  The session.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @return ?Refusal A refusal: `tooEarly`; `notTeachingTime` where an early one is refused outright.
     */
    public function startRefusal(Session $session, bool $allowEarly): ?Refusal
    {
        return $this->refusal($session, $allowEarly, 'Start it anyway?', RefusalCode::NotTeachingTime, 'You can\'t start this class until %s.');
    }

    /**
     * The moment from which a session is begun without a word: its start less the organization's minutes.
     *
     * @param  Session  $session  The session.
     */
    public function takenFrom(Session $session): \DateTimeImmutable
    {
        return $this->opensAt($session->starts_at);
    }

    /**
     * The moment from which a session that starts at a moment is begun without a word, which a session's read
     * answers as `checkInOpensAt`: that start less the organization's minutes. Where an early one is refused
     * outright, it is the moment from which one is taken at all.
     *
     * @param  \DateTimeInterface  $startsAt  When the session starts.
     */
    public function opensAt(\DateTimeInterface $startsAt): \DateTimeImmutable
    {
        $minutes = max(1, $this->settings->integer(SessionSettings::EARLY_CHECK_IN_MINUTES));

        return \DateTimeImmutable::createFromInterface($startsAt)->modify('-'.$minutes.' minutes');
    }

    /**
     * The refusal of a session begun too early; null where it is not.
     *
     * @param  Session  $session  The session.
     * @param  bool  $allowEarly  Whether the caller confirmed an early one.
     * @param  string  $question  What the warning asks.
     * @param  RefusalCode  $plain  The code of the refusal where an early one is refused outright.
     * @param  string  $until  The words of that refusal, with the moment it is taken from in place of `%s`.
     */
    private function refusal(Session $session, bool $allowEarly, string $question, RefusalCode $plain, string $until): ?Refusal
    {
        $from = $this->takenFrom($session);
        if ($this->days->now() >= $from) {
            return null;
        }
        if ($this->settings->boolean(SessionSettings::EARLY_CHECK_IN_REFUSED)) {
            $local = $this->days->local($from);
            $words = sprintf($until, $local->format(self::TIME_WORDS).' on '.$local->format(self::DAY_WORDS));

            return new Refusal($plain, $words, 'The event starts later than the organization\'s minutes from now, and an early one is refused.');
        }
        if ($allowEarly) {
            return null;
        }
        $start = $this->days->local($session->starts_at);

        return new Refusal(
            RefusalCode::TooEarly,
            'This class starts '.$start->format(self::DAY_WORDS).' at '.$start->format(self::TIME_WORDS).'. '.$question,
            'The event starts later than the organization\'s minutes from now. Send allowEarly to take it anyway, or send it again from opensAt.',
            opensAt: $from,
        );
    }
}
