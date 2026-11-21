<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Models\People\Person;
use App\Services\Access\CredentialScan;

/**
 * What {@see CredentialScan} found a scanned text to be (docs/design.md ACC-4, ACC-5, SEC-10): nobody's,
 * with no person, no type and no reason; a person's credential that does not work now, with the person,
 * the type and the reason, a reason of a credential alone; a person's credential that works and was
 * used once, with the person, the type and what an allowed answer would also tell; or, for an ask, a
 * person's credential that works and was not used, which tells nothing. A person's credential
 * also carries the row key of its record, where its type keeps one, so the decider can read what a class
 * pass is for and the record can name the pass. It holds nothing of what was scanned, and it says nothing of whether the person may come in, which is the one decider's
 * alone (P5, ACC-1).
 */
final readonly class ScannedCredential
{
    /**
     * @param  ?Person  $person  The person who stands, whose the credential is; null for nobody's.
     * @param  ?AccessCredentialType  $type  The type of credential; null for nobody's.
     * @param  ?AccessReason  $refusal  Why the person's credential does not work now; null where it was used, and for nobody's.
     * @param  ?AccessNotice  $notice  What using it also tells; null for nothing, and always where it was not used.
     * @param  ?int  $credentialKey  The row key of the credential's record; null for nobody's, and where its type keeps none.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    private function __construct(
        public ?Person $person,
        public ?AccessCredentialType $type,
        public ?AccessReason $refusal,
        public ?AccessNotice $notice,
        public ?int $credentialKey = null,
    ) {
        if ($person === null && ($type !== null || $refusal !== null || $notice !== null || $credentialKey !== null)) {
            throw new \InvalidArgumentException('A text that is nobody\'s has no type, no reason and nothing to tell.');
        }
        if ($person !== null && $type === null) {
            throw new \InvalidArgumentException('A person\'s credential has a type.');
        }
        if ($refusal !== null && ($notice !== null || ! $refusal->isOfCredential())) {
            throw new \InvalidArgumentException('A credential is refused only for a reason of a credential, and then tells nothing.');
        }
    }

    /**
     * The text is nobody's: no credential, a credential nobody holds, or one of a person no longer on record.
     */
    public static function nobody(): self
    {
        return new self(null, null, null, null);
    }

    /**
     * The text is a person's credential that does not work now, and it was not used.
     *
     * @param  Person  $person  Whose it is.
     * @param  AccessCredentialType  $type  Its type.
     * @param  AccessReason  $reason  Why it does not work, a reason of a credential.
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     */
    public static function refused(Person $person, AccessCredentialType $type, AccessReason $reason, ?int $credentialKey = null): self
    {
        return new self($person, $type, $reason, null, $credentialKey);
    }

    /**
     * The text is a person's credential that works, and it was used once.
     *
     * @param  Person  $person  Whose it is.
     * @param  AccessCredentialType  $type  Its type.
     * @param  ?AccessNotice  $notice  What using it also tells; null for nothing.
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     */
    public static function used(Person $person, AccessCredentialType $type, ?AccessNotice $notice = null, ?int $credentialKey = null): self
    {
        return new self($person, $type, null, $notice, $credentialKey);
    }

    /**
     * The text is a person's credential that works, and it was not used: what an ask finds, which claims
     * nothing, so a notice the credential carries stays owed to the next use.
     *
     * @param  Person  $person  Whose it is.
     * @param  AccessCredentialType  $type  Its type.
     * @param  ?int  $credentialKey  The row key of the credential's record; null where its type keeps none.
     */
    public static function found(Person $person, AccessCredentialType $type, ?int $credentialKey = null): self
    {
        return new self($person, $type, null, null, $credentialKey);
    }
}
