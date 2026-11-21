<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarToSign;
use App\Http\Controllers\Portal\Agreements\AgreementReturn;
use App\Http\Controllers\Public\Events\MemberSide;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What an event asks the person reading it to sign that they have not, as the server answers it
 * (`yours.toSign`, or an event walk-in code's, docs/design.md AGR-5, CNT-7), in the server's order, each
 * with its title and the page that signs it, which comes back to the event's panel. The event's own
 * panel, its member's side and the person's registrations draw it. Nothing is decided here: a document
 * is still to sign only where the server names it so.
 */
final readonly class EventToSign
{
    /**
     * @param  UrlGenerator  $urls  The page that signs each.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * Each agreement the server names as still to sign, in its order, with its document id, its title and
     * the page that signs it. The title is the event's own document of that id, as its `documents` give
     * it; the one the event does not list is the liability waiver where the event asks it, and is
     * otherwise called by the plain words of an agreement.
     *
     * @param  CalendarEvent  $event  The event, with the documents its course carries.
     * @param  list<CalendarToSign>  $asked  What the server says is still to sign.
     * @return list<array{documentId: string, title: string, href: string, waiver: bool}>
     */
    public function of(CalendarEvent $event, array $asked): array
    {
        $titles = [];
        foreach ($event->documents ?? [] as $document) {
            $titles[$document->id] = $document->title;
        }
        $signs = [];
        foreach ($asked as $sign) {
            $title = $titles[$sign->documentId] ?? null;
            $signs[] = [
                'documentId' => $sign->documentId,
                'title' => $title ?? ($event->waiverAsked === true ? MemberSide::WAIVER_TITLE : MemberSide::AGREEMENT_TITLE),
                'href' => $this->urls->route('portal.agreements.sign', ['documentId' => $sign->documentId, 'versionNumber' => $sign->versionNumber, AgreementReturn::EVENT => $event->id], false),
                'waiver' => $title === null && $event->waiverAsked === true,
            ];
        }

        return $signs;
    }

    /**
     * What the person still has to sign of the event, as the server answers it to them ({@see self::of()});
     * empty where it answers nothing of theirs.
     *
     * @param  CalendarEvent  $event  The event, as the server answered it to the person.
     * @return list<array{documentId: string, title: string, href: string, waiver: bool}>
     */
    public function yours(CalendarEvent $event): array
    {
        return $this->of($event, $event->yours->toSign ?? []);
    }

    /**
     * Whether the event has started: its first meeting starts at or before now. A document still to sign
     * is then marked "Sign it", not "Sign it before the class".
     *
     * @param  CalendarEvent  $event  The event.
     * @param  \DateTimeInterface  $now  Now.
     */
    public static function started(CalendarEvent $event, \DateTimeInterface $now): bool
    {
        $first = $event->meetings[0] ?? null;

        return $first !== null && $first->startsAt <= $now;
    }
}
