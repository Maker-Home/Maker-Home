<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;

/**
 * What using a credential once came to (docs/design.md ACC-5, ACC-26): used, with what an allowed answer
 * then also tells the person, or refused for a reason of the credential alone, which the one decider
 * answers at the first step of ACC-2. A use that refuses carries no notice.
 */
final readonly class CredentialUse
{
    /**
     * @param  ?AccessReason  $refusal  Why it could not be used; null where it was.
     * @param  ?AccessNotice  $notice  What an allowed answer also tells; null for nothing, and always for
     *                                 a refusal.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    private function __construct(
        public ?AccessReason $refusal,
        public ?AccessNotice $notice,
    ) {
        if ($refusal !== null && ($notice !== null || ! $refusal->isOfCredential())) {
            throw new \InvalidArgumentException('A use is refused only for a reason of a credential, and then tells nothing.');
        }
    }

    /**
     * The credential was used.
     *
     * @param  ?AccessNotice  $notice  What an allowed answer also tells; null for nothing.
     */
    public static function used(?AccessNotice $notice = null): self
    {
        return new self(null, $notice);
    }

    /**
     * The credential could not be used.
     *
     * @param  AccessReason  $reason  Why, a reason of a credential.
     */
    public static function refused(AccessReason $reason): self
    {
        return new self($reason, null);
    }
}
