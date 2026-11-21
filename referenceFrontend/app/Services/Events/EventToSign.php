<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarToSign;
use App\ApiClient\Registration;
use App\Http\Controllers\Portal\Agreements\AgreementReturn;
use App\Http\Controllers\Portal\Agreements\ChildAgreementReturn;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What an event asks the person reading it to sign that they have not, as the server answers it
 * (`yours.toSign`, or an event walk-in code's, docs/design.md AGR-5, CNT-7), in the server's order, each
 * with its title and the page that signs it, which comes back to the event's panel. The event's own
 * panel, its member's side and the person's registrations draw it. Nothing is decided here: a document
 * is still to sign only where the server names it so, by the title the server gives.
 */
final readonly class EventToSign
{
    /**
     * @param  UrlGenerator  $urls  The page that signs each.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * Each agreement the server names as still to sign, in its order, with its document id, its title as
     * the server names it, and the page that signs it. It is the liability waiver where the event asks
     * the waiver and its `documents` do not list that document, since the course's own agreements are
     * listed there.
     *
     * @param  CalendarEvent  $event  The event, with the documents its course carries.
     * @param  list<CalendarToSign>  $asked  What the server says is still to sign.
     * @return list<array{documentId: string, title: string, href: string, waiver: bool}>
     */
    public function of(CalendarEvent $event, array $asked): array
    {
        $listed = [];
        foreach ($event->documents ?? [] as $document) {
            $listed[$document->id] = true;
        }
        $signs = [];
        foreach ($asked as $sign) {
            $signs[] = [
                'documentId' => $sign->documentId,
                'title' => $sign->title,
                'href' => $this->urls->route('portal.agreements.sign', ['documentId' => $sign->documentId, 'versionNumber' => $sign->versionNumber, AgreementReturn::EVENT => $event->id], false),
                'waiver' => ! isset($listed[$sign->documentId]) && $event->waiverAsked === true,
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
     * What a registration's person still has to sign of its event, as the registration's own `toSign`
     * names it (AGR-5), in the server's order, each by its title with the page that signs it: for a
     * child, the guardian's page that signs it for them, which comes back to the child's registrations
     * ({@see ChildAgreementReturn}); otherwise the person's own, which comes back to
     * the event. Empty where the server names nothing, or tells the caller nothing (null).
     *
     * @param  Registration  $registration  The registration, as the list of a person's registrations answers it.
     * @param  ?string  $childId  The child's id where a guardian reads their child's registrations; null for the person's own.
     * @return list<array{title: string, href: string}>
     */
    public function ofRegistration(Registration $registration, ?string $childId): array
    {
        $signs = [];
        foreach ($registration->toSign ?? [] as $sign) {
            $signs[] = [
                'title' => $sign->title,
                'href' => $childId === null
                    ? $this->urls->route('portal.agreements.sign', ['documentId' => $sign->documentId, 'versionNumber' => $sign->versionNumber, AgreementReturn::EVENT => $registration->eventId], false)
                    : $this->urls->route('portal.profile.child.agreement', ['personId' => $childId, 'documentId' => $sign->documentId, 'versionNumber' => $sign->versionNumber, AgreementReturn::FROM => ChildAgreementReturn::FROM_REGISTRATIONS], false),
            ];
        }

        return $signs;
    }
}
