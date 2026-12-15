<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Sessions\Session;

/**
 * A check-in that waits on what its class asks to be signed, as a signature request is made for it under
 * the session's lock (docs/design.md AGR-6, CNT-7): the class, the check-in as stored and locked, the person who
 * waits, and the one document the request asks, with the version it stands at.
 */
final readonly class WaitingCheckIn
{
    /**
     * @param  Session  $session  The class, locked for share.
     * @param  CheckIn  $checkIn  The check-in, locked for update.
     * @param  Person  $person  The person registered, who waits.
     * @param  Document  $document  The document that must be signed that the request asks, one the person is not current in.
     * @param  DocumentVersion  $version  The version it stands at.
     */
    public function __construct(
        public Session $session,
        public CheckIn $checkIn,
        public Person $person,
        public Document $document,
        public DocumentVersion $version,
    ) {}
}
