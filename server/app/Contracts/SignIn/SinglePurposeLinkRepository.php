<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Stubs\SinglePurposeLinkTypes;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-20): a link of one type for one record, whose
 * secret is exchanged for a token of the type's scope. A part asks for one where its message carries it,
 * in the worker that sends the message, in a short transaction of its own before the send, and puts the
 * secret into the notification's secret parameter (R42): never into a job's payload or a hook's facts.
 * Whether the link still works is derived from its record, which the type's owner answers in
 * {@see SinglePurposeLinkTypes}.
 *
 * Until the sign-in part binds its own, the default refuses with `unavailable`.
 */
interface SinglePurposeLinkRepository
{
    /**
     * Issue a link of a type for a record.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record it is for, of the type's subject.
     * @return string|Refusal The link's secret, shown this once and kept only as a fingerprint. Refused with
     *                        `unavailable` where links cannot be issued, and `notFound` where the record
     *                        does not stand.
     */
    public function issue(SinglePurposeLinkType $type, string $recordId): string|Refusal;

    /**
     * The public id of the link a sign-in session was made by exchanging, by which every session exchanged
     * from one link is counted as one source (SEC-32); null for a session no link was exchanged for.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    public function findLinkId(PublicId $signInSessionId): ?PublicId;

    /**
     * Make a record's links of one type go to another person, inside the caller's transaction: each link
     * issued for it, and each session of the type `link` exchanged from one, now names that person, so a
     * link and a token already in hand go on working once the record's part says the record goes to them
     * (docs/design.md EVT-4, SEC-32). Each row is written through the audit path. A link to an address and
     * no person is left as it is.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The public id of the record.
     * @param  Person  $person  The person they go to now.
     */
    public function moveToPerson(SinglePurposeLinkType $type, string $recordId, Person $person): void;
}
