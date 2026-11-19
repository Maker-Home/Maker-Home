<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * The agreement a signature request asks (docs/design.md AGR-6): its key, the version to read and sign,
 * and its name. Its text is read with readAgreementVersion.
 */
final readonly class SignatureRequestAgreement
{
    /**
     * @param  string  $key  The agreement's key.
     * @param  int  $versionNumber  The version to sign.
     * @param  string  $name  The agreement's name.
     */
    public function __construct(
        public string $key,
        public int $versionNumber,
        public string $name,
    ) {}
}
