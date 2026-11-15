<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Seams\SeamDefault;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Single-purpose links until the sign-in part binds its own (docs/design.md SEC-32): none is issued, so a
 * message that would carry one is not sent with a link that could not be exchanged.
 */
final readonly class RefusingSinglePurposeLinks implements SeamDefault, SinglePurposeLinks
{
    /**
     * Issue none.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     * @param  string  $recordId  The record it would be for.
     */
    #[\Override]
    public function issue(SinglePurposeLinkKind $kind, string $recordId): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Links of this kind cannot be sent yet.', 'Nothing issues single-purpose links in this server yet.');
    }

    /**
     * No session was exchanged for a link here.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    #[\Override]
    public function linkIdOf(PublicId $signInSessionId): null
    {
        return null;
    }
}
