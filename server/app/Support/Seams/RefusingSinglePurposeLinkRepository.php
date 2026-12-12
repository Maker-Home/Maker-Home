<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Seams\SeamDefault;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Single-purpose links until the sign-in part binds its own (docs/design.md SEC-32): none is issued, so a
 * message that would carry one is not sent with a link that could not be exchanged.
 */
final readonly class RefusingSinglePurposeLinkRepository implements SeamDefault, SinglePurposeLinkRepository
{
    /**
     * Issue none.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record it would be for.
     */
    #[\Override]
    public function issue(SinglePurposeLinkType $type, string $recordId): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Links of this type cannot be sent yet.', 'Nothing issues single-purpose links in this server yet.');
    }

    /**
     * No session was exchanged for a link here.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    #[\Override]
    public function findLinkId(PublicId $signInSessionId): null
    {
        return null;
    }

    /**
     * No link was issued here, so none moves.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record.
     * @param  Person  $person  The person they would go to.
     */
    #[\Override]
    public function moveToPerson(SinglePurposeLinkType $type, string $recordId, Person $person): void {}
}
