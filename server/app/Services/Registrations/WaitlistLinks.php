<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;

/**
 * The single-purpose link of a place on a session's waitlist (docs/design.md EVT-31, SEC-32): it reads that
 * one place, leaves it, and takes a seat offered to it. It goes to the person, or to the address alone for
 * a place made without signing in, and works while the place waits or holds an offer. It opens a page of
 * the frontend with the secret in its query, never its path (LOG-3), and opening it changes nothing. A
 * link is made only in the worker that sends the message it is in.
 */
final readonly class WaitlistLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = FrontendPaths::WAITLIST_LINK;

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  WaitlistReader  $reader  The places.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private WaitlistReader $reader,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of the link of a place, made now; null where no first-party frontend is registered.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     */
    public function link(SessionWaitlistEntry $entry): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::WaitlistEntry, $entry->public_id);

        return $secret instanceof Refusal ? null : $frontend->to(self::PATH, ['secret' => $secret]);
    }

    /**
     * A place a link is issued for, with whom it goes to: its person, or its address.
     *
     * @param  string  $entryId  The place's public id.
     */
    public function subject(string $entryId): ?LinkSubject
    {
        $entry = $this->reader->find($entryId);
        if ($entry === null) {
            return null;
        }
        if ($entry->person_id === null) {
            return $entry->address === null ? null : new LinkSubject($entry, null, $entry->address);
        }
        $person = Person::query()->whereKey($entry->person_id)->first();

        return $person === null ? null : new LinkSubject($entry, $person);
    }

    /**
     * Whether the link of a place still works: the place has not ended.
     *
     * @param  string  $entryId  The place's public id.
     */
    public function stands(string $entryId): bool
    {
        return $this->reader->find($entryId)?->ended_at === null && $this->reader->find($entryId) !== null;
    }
}
