<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;

/**
 * The day's number of asks for a link that confirms an address a person's messages go to (docs/design.md
 * SEC-14, SEC-16, R242, R249): asks are counted, never links made, so an ask for an address another
 * person signs in with, which makes no link, spends one of the person's number as any other does, and
 * the answer never tells who is on file; and a try of the same ask again, after a transport could not take
 * it, spends nothing more, so a transport that fails for a while never uses up the person's day.
 *
 * An ask is named by an id that stays the same on every try of the work that carries it out: the hook's
 * id for the listener, the job's own id for the job. Whether it is within the number is decided at its
 * first try and kept for a day under that id. Written outside any transaction, in the cache every server
 * process shares, as the worker runs.
 */
final readonly class MessageAddressAsks
{
    /** A day, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  RateLimiter  $limiter  Counts the person's asks.
     * @param  Repository  $cache  Keeps what was decided for each ask.
     * @param  SettingsReader  $settings  The day's number.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
    ) {}

    /**
     * Whether an ask is within the person's day's number, counting it the first time it is seen.
     *
     * @param  Person  $person  The person whose address it is.
     * @param  string  $ask  The ask's id, the same on every try of it.
     */
    public function within(Person $person, string $ask): bool
    {
        $key = 'signInPages:messageAddressAsk:'.hash('sha256', $person->public_id."\n".$ask);
        $decided = $this->cache->get($key);
        if (is_bool($decided)) {
            return $decided;
        }
        $within = $this->limiter->hit('signInPages:messageAddressAsks:'.$person->public_id, self::DAY)
            <= $this->settings->integer(SignInPagesSettings::MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY);
        $this->cache->put($key, $within, self::DAY);

        return $within;
    }
}
