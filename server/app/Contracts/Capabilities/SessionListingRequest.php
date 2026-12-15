<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Sessions\SessionRegistration;

/**
 * What a listing of a session says, for a publisher to publish, update or unpublish (docs/design.md EVT-13,
 * EVT-38). It is what the public may read of the session and nothing of a person: no one registered, no
 * instructor and no link to an online session, which registered people alone are sent.
 *
 * The wording is the core's. The title and the text are plain text, with nothing escaped for any place: the
 * publisher escapes what its place reads as markup, so every character shows as written.
 */
final readonly class SessionListingRequest
{
    /**
     * @param  string  $idempotencyKey  Made by the core from the listing it serves, so a call asked again
     *                                  publishes nothing twice.
     * @param  string  $title  The session's title.
     * @param  string  $text  What the listing says of the session, as plain text.
     * @param  string  $url  The url of the session's page here, where a person registers and pays.
     * @param  list<SessionListingDate>  $dates  Each date the listing names, in time order: one session's
     *                                           start and end, or those of a run of repeats' sessions to
     *                                           come (R421).
     * @param  string  $location  Where it is, in words, as the session's page names it (EVT-29).
     * @param  SessionRegistration  $registration  How a person comes, in the session's own terms (EVT-28).
     * @param  ?SessionListingPicture  $picture  The session's picture, by a URL anyone can read; null where
     *                                           it has none, and for the short listing of a session for
     *                                           members, which carries none. A publisher that shows no
     *                                           picture leaves it.
     *
     * @throws PluginNonsense When the key, the title or the url is empty.
     */
    public function __construct(
        public string $idempotencyKey,
        public string $title,
        public string $text,
        public string $url,
        public array $dates,
        public string $location,
        public SessionRegistration $registration,
        public ?SessionListingPicture $picture = null,
    ) {
        if (trim($idempotencyKey) === '' || trim($title) === '' || trim($url) === '') {
            throw new PluginNonsense('A listing has an idempotency key, a title and a url.');
        }
    }
}
