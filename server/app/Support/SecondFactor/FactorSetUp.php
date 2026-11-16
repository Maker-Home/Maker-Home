<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

use App\Enums\SecondFactor\SecondFactorType;
use App\Support\PublicId;

/**
 * A second factor just set up (docs/design.md SEC-2): which type, its record's id, and the recovery codes
 * that came with it, which are shown this once and kept only as fingerprints.
 */
final readonly class FactorSetUp
{
    /**
     * @param  SecondFactorType  $type  An authenticator app, or a passkey or security key.
     * @param  PublicId  $id  The record's id.
     * @param  list<string>  $recoveryCodes  The person's new recovery codes, as they are shown.
     */
    public function __construct(
        public SecondFactorType $type,
        public PublicId $id,
        #[\SensitiveParameter] public array $recoveryCodes,
    ) {}
}
