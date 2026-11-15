<?php

declare(strict_types=1);

namespace App\Contracts\SignIn;

use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkKinds;

/**
 * Single-purpose links (docs/design.md SEC-32, API-19, API-20): a link of one kind for one record, whose
 * secret is exchanged for a token of the kind's scope. A part asks for one where its message carries it,
 * in the worker that sends the message, in a short transaction of its own before the send, and puts the
 * secret into the notification's secret parameter (R42): never into a job's payload or a hook's facts.
 * Whether the link still works is derived from its record, which the kind's owner answers in
 * {@see SinglePurposeLinkKinds}.
 *
 * Until the sign-in part binds its own, the default refuses with `unavailable`.
 */
interface SinglePurposeLinks
{
    /**
     * Issue a link of a kind for a record.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The public id of the record it is for, of the kind's subject.
     * @return string|Refusal The link's secret, shown this once and kept only as a fingerprint. Refused with
     *                        `unavailable` where links cannot be issued, and `notFound` where the record
     *                        does not stand.
     */
    public function issue(SinglePurposeLinkKind $kind, string $recordId): string|Refusal;

    /**
     * The public id of the link a sign-in session was made by exchanging, by which every session exchanged
     * from one link is counted as one source (SEC-32); null for a session no link was exchanged for.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    public function linkIdOf(PublicId $signInSessionId): ?PublicId;
}
