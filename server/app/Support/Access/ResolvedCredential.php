<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessCredentialKind;
use App\Support\PublicId;

/**
 * Whose a credential a reader was shown is, as its kind's resolver found it (docs/design.md ACC-4): the
 * kind, and the person by their public id as the credential's record names them now. It holds nothing of
 * what was shown, so it can be logged, recorded and passed to the decider. It says only whose the
 * credential is, never whether that person may go in, which is the decider's alone (P5, ACC-1).
 */
final readonly class ResolvedCredential
{
    /**
     * @param  AccessCredentialKind  $kind  The kind of credential it is.
     * @param  PublicId  $personId  The person it belongs to, as its record names them now.
     */
    public function __construct(
        public AccessCredentialKind $kind,
        public PublicId $personId,
    ) {}
}
