<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Support\PublicId;

/**
 * Whose a credential a reader was shown is, as its type's resolver found it (docs/design.md ACC-4,
 * ACC-5): the type, the person by their public id as the credential's record names them now and, for a
 * credential that is that person's and still does not let anyone in now, the reason, which the one
 * decider answers at the first step of ACC-2. It holds nothing of what was shown, so it can be passed to
 * the decider; it says only whose the credential is and whether the credential itself works, never
 * whether that person may go in, which is the decider's alone (P5, ACC-1).
 *
 * For the type's step that uses a credential once, it carries the row key of the credential's record and
 * the moment the credential says it was made. Neither leaves the server, and neither is logged or kept.
 */
final readonly class ResolvedCredential
{
    /**
     * @param  AccessCredentialType  $type  The type of credential it is.
     * @param  PublicId  $personId  The person it belongs to, as its record names them now.
     * @param  ?AccessReason  $refusal  Why the credential, though it is the person's, does not work now:
     *                                  a reason of a credential alone; null where it works.
     * @param  ?int  $credentialKey  The row key of the credential's record, which its type's step of use
     *                               reads; null where the type keeps none for that step.
     * @param  ?\DateTimeImmutable  $issuedAt  When the credential says it was made, for one made anew each
     *                                         time it is shown; null for one that is the same every time.
     *
     * @throws \InvalidArgumentException When the reason is not one a credential gives by itself.
     */
    public function __construct(
        public AccessCredentialType $type,
        public PublicId $personId,
        public ?AccessReason $refusal = null,
        public ?int $credentialKey = null,
        public ?\DateTimeImmutable $issuedAt = null,
    ) {
        if ($refusal !== null && ! $refusal->isOfCredential()) {
            throw new \InvalidArgumentException('A credential is refused by itself only for a reason of a credential.');
        }
    }
}
