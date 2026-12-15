<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionState;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Closures\PeriodSession;
use App\Support\Admin\Sessions\SessionStates;

/**
 * The sessions in a closure's period (docs/design.md EVT-27), read with the operation that lists sessions,
 * `listSessions`, in every state, as it lists them to an admin who reads every session, over a span of days,
 * page after page. A session is in the period where it starts before the period ends and ends after it
 * starts, as the server reads it. The span asked starts the day before the period's first day, where the
 * organization is, so a session that began the evening before is found too. The whole span is one list,
 * however long the period: the list holds an admin who reads every session to its page alone. The sessions
 * are in the order of their start.
 */
final readonly class PeriodSessions
{
    /** The largest page the API gives. */
    private const int PAGE = 200;

    /** The most pages read: more sessions than a closure can name. */
    private const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's zone, in which the span's days are given.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
    ) {}

    /**
     * The sessions in the period in these states.
     *
     * @param  \DateTimeImmutable  $startsAt  When the period starts.
     * @param  \DateTimeImmutable  $endsAt  When it ends.
     * @param  list<SessionState>  $states  The states kept: published alone while declaring, and canceled
     *                                      beside it on a closure's own page.
     * @return list<PeriodSession>|Refusal The sessions, or the list's refusal.
     */
    public function between(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, array $states): array|Refusal
    {
        $zone = $this->time->zone();
        $from = $startsAt->setTimezone($zone)->modify('-1 day')->format('Y-m-d');
        $until = $endsAt->setTimezone($zone)->format('Y-m-d');
        if ($until < $from) {
            $until = $from;
        }
        $found = [];
        $every = SessionStates::every();
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $sessions = $this->pool->listSessions(from: $from, until: $until, state: $every, cursor: $cursor, limit: self::PAGE)->answer();
            if ($sessions instanceof Refusal) {
                return $sessions;
            }
            foreach ($sessions->items as $session) {
                if ($session->startsAt < $endsAt && $session->endsAt > $startsAt && in_array($session->state, $states, true)) {
                    $found[] = new PeriodSession($session);
                }
            }
            $cursor = $sessions->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        usort($found, static fn (PeriodSession $one, PeriodSession $other): int => $one->session->startsAt <=> $other->session->startsAt);

        return $found;
    }
}
