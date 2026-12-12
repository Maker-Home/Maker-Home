<?php

declare(strict_types=1);

namespace App\Services\CalendarFeeds;

use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Models\CalendarFeeds\CalendarFeed;
use App\Models\People\Person;
use App\Support\CalendarFeeds\CalendarFeedSecret;
use App\Support\CalendarFeeds\MadeCalendarFeed;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The private calendar feeds' secrets (docs/design.md EVT-14, API-23, LOG-3): the one place a person's feed
 * address is made, replaced and checked.
 *
 * Making an address deletes the person's feed before, if there is one, and makes a new one with a new
 * secret, in one transaction under the person's lock, so the old address stops at once and two made at
 * once leave one standing. The secret is 256 random bits; the record keeps its fingerprint alone, and the
 * text is handed back once, to be shown in the address. A check costs the same whether the person has a
 * feed or not.
 *
 * The log names a feed by its id and its person's, and never by its secret or its address.
 */
final readonly class CalendarFeeds
{
    /** How long making an address waits for another of the same person's, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The person's lock while their address is made.
     * @param  RandomSource  $random  The secret.
     * @param  LoggerInterface  $log  Says that an address was made, by the feed's id.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private RandomSource $random,
        private LoggerInterface $log,
    ) {}

    /**
     * Make a new address of a person's feed, which stops the one before. The caller has its actor set.
     *
     * @param  Person  $person  Whose feed it is.
     *
     * @throws \RuntimeException When another address of the person holds its lock past the wait.
     */
    public function make(Person $person): MadeCalendarFeed
    {
        return $this->connections->connection()->transaction(function () use ($person): MadeCalendarFeed {
            if (! $this->locks->acquireForTransaction('calendarFeeds.person.'.$person->id, self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another address of this person\'s calendar feed is still being made.');
            }
            CalendarFeed::query()->where('person_id', $person->id)->first()?->delete();
            $secret = CalendarFeedSecret::made($this->random);
            $feed = new CalendarFeed(['person_id' => $person->id, 'fingerprint' => $secret->fingerprint()]);
            $feed->save();
            $this->log->info('Calendar feed address made', ['calendarFeedId' => $feed->public_id, 'personId' => $person->public_id]);

            return new MadeCalendarFeed($feed, $secret);
        });
    }

    /**
     * Whether a text is the secret of a person's feed address now. A person with no feed holds none, and
     * is checked against a fingerprint no secret has, so the check costs the same.
     *
     * @param  Person  $person  Whose feed the address names.
     * @param  string  $secret  The secret sent.
     */
    public function holdsSecret(Person $person, #[\SensitiveParameter] string $secret): bool
    {
        $feed = CalendarFeed::query()->where('person_id', $person->id)->first();
        $stored = $feed === null ? str_repeat('-', 64) : $feed->fingerprint;

        return hash_equals($stored, CalendarFeedSecret::fingerprintOf($secret)) && $feed !== null;
    }

    /**
     * Delete a person's feed, so its address stops, inside the caller's transaction: a person merged into
     * another keeps no address of their own, and the person kept makes theirs anew.
     *
     * @param  Person  $person  The person.
     */
    public function removeOf(Person $person): void
    {
        CalendarFeed::query()->where('person_id', $person->id)->lockForUpdate()->first()?->delete();
    }
}
