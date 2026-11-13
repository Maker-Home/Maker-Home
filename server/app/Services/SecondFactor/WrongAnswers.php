<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Models\People\Person;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter;
use Psr\Clock\ClockInterface;

/**
 * Wrong second-factor answers, counted against the person they were meant for (docs/design.md SEC-7,
 * SEC-20): the sign-in class's limit by target, a setting, over a window of a minute, in Laravel's
 * limiter, which holds across every server process. Only a wrong answer counts. Once a person is over
 * the limit every answer for them is refused, unchecked, until the window ends, and the refusal is
 * written as a security event an admin sees; the person is slowed, never locked out.
 */
final readonly class WrongAnswers
{
    /** The window the answers are counted over, in seconds. */
    private const int WINDOW_SECONDS = 60;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter.
     * @param  SettingsReader  $settings  The limit.
     * @param  SecurityEvents  $events  Writes a refusal over the limit.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private ClockInterface $clock,
    ) {}

    /**
     * The refusal for a person over the limit, written as a security event; null while they are under it.
     *
     * @param  Person  $person  The person the answer is meant for.
     */
    public function overLimit(Person $person): ?Refusal
    {
        $key = self::key($person);
        if (! $this->limiter->tooManyAttempts($key, $this->settings->integer(RateLimitSettings::perTarget(RateLimitClass::SignIn)))) {
            return null;
        }
        $endsAt = CarbonImmutable::instance($this->clock->now())->utc()->addSeconds($this->limiter->availableIn($key));
        $this->events->countOverLimit(RateLimitClass::SignIn, CountedBy::Target, self::subject($person), $endsAt);

        return StandardRefusals::overLimit();
    }

    /**
     * Count one wrong answer for a person.
     *
     * @param  Person  $person  The person the answer was meant for.
     */
    public function count(Person $person): void
    {
        $this->limiter->hit(self::key($person), self::WINDOW_SECONDS);
    }

    /**
     * What the limit counts: the person, by their public id.
     *
     * @param  Person  $person  The person.
     */
    private static function subject(Person $person): string
    {
        return 'secondFactor:'.$person->public_id;
    }

    /**
     * The limiter's key for a person.
     *
     * @param  Person  $person  The person.
     */
    private static function key(Person $person): string
    {
        return 'rateLimit:'.RateLimitClass::SignIn->value.':'.CountedBy::Target->value.':'.hash('sha256', self::subject($person));
    }
}
