<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Services\Sessions\RosterReader;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\RosterLine;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/teaching/{sessionId}/messages`: the class's threads (docs/design.md EVT-46, POR-12), which the
 * line of messages in the teaching card's summary opens in the kit's modal, a page of its own with script off.
 * Each person on the roster with messages about their registration, those with a message unread to the person
 * first, then the newest thread first: the name with a dot while unread, the newest message's first line,
 * "You: " before it where the class's side wrote it, and when it was written. Each opens the person's thread
 * ({@see ShowTeachingMessages}) in the same dialog, whose read marks it read, so the card is redrawn once the
 * dialog closes. It is built from the roster's rows, which carry the counts, and reads no list of its own. People
 * who have not written are not listed.
 */
final readonly class ShowClassMessages
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RosterReader  $roster  The roster, whose rows carry the counts of messages.
     * @param  PortalResponses  $responses  The page when the class cannot be read.
     * @param  OrganizationTime  $organization  The time zone a moment is said in.
     * @param  ClockInterface  $clock  Today, against which a moment is said.
     * @param  UrlGenerator  $urls  Each thread, and the way back.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RosterReader $roster,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionId  The class.
     */
    public function __invoke(string $sessionId): Response
    {
        $this->access->token();
        $linesAsked = $this->roster->ask($sessionId);
        $session = $this->pool->readSession($sessionId)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', ShowTeachingCard::MESSAGES);
        }
        $lines = $this->roster->lines($sessionId, $linesAsked);
        $zone = $this->organization->zone();
        $written = is_array($lines) ? self::threads($lines) : [];
        $count = array_sum(array_map(static fn (RosterLine $line): int => $line->messageCount ?? 0, $written));
        $unread = array_sum(array_map(static fn (RosterLine $line): int => $line->unreadMessageCount ?? 0, $written));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return new Response($this->views->make('portal.teaching.threads', [
            'title' => ShowTeachingCard::MESSAGES,
            'line' => $session->title.', '.$session->startsAt->setTimezone($zone)->format('D j F').($count > 0 ? ' · '.($count === 1 ? '1 message' : $count.' messages').($unread > 0 ? ', '.$unread.' unread' : '') : ''),
            'refused' => $lines instanceof ShownRefusal ? $lines : null,
            'threads' => array_map(fn (RosterLine $line): array => [
                'name' => $line->name,
                'unread' => ($line->unreadMessageCount ?? 0) > 0,
                'excerpt' => $line->lastMessageExcerpt === null ? null : ($line->lastMessageYours ? 'You: ' : '').$line->lastMessageExcerpt,
                'when' => $line->lastMessageAt === null ? null : self::when($line->lastMessageAt, $now, $zone),
                'href' => $this->urls->route('portal.teaching.messages', ['sessionId' => $sessionId, 'registrationId' => $line->registrationId]),
            ], $written),
            'back' => $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]),
        ])->render());
    }

    /**
     * The people with messages, those with one unread first, then the newest thread first.
     *
     * @param  list<RosterLine>  $lines  The roster.
     * @return list<RosterLine>
     */
    public static function threads(array $lines): array
    {
        $written = array_values(array_filter($lines, static fn (RosterLine $line): bool => ($line->messageCount ?? 0) > 0));
        usort($written, static fn (RosterLine $one, RosterLine $other): int => [($other->unreadMessageCount ?? 0) > 0, $other->lastMessageAt?->getTimestamp() ?? 0] <=> [($one->unreadMessageCount ?? 0) > 0, $one->lastMessageAt?->getTimestamp() ?? 0]);

        return $written;
    }

    /**
     * When a message was written, as a list of threads says it: the time today, "Yesterday", and the day before
     * that.
     *
     * @param  \DateTimeImmutable  $at  When it was written.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function when(\DateTimeImmutable $at, \DateTimeImmutable $now, \DateTimeZone $zone): string
    {
        $local = $at->setTimezone($zone);
        $today = $now->setTimezone($zone)->format('Y-m-d');

        return match ($local->format('Y-m-d')) {
            $today => $local->format('g:i a'),
            $now->setTimezone($zone)->modify('-1 day')->format('Y-m-d') => 'Yesterday',
            default => $local->format('D j M'),
        };
    }
}
