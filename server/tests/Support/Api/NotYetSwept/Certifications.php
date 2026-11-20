<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Certifications` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Certifications
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'changeCertification',
        'createCertification',
        'deleteCertification',
        'grantCertification',
        'previewCertificationPermissions',
        'revokeCertificationHolding',
        'setCertificationPermissions',
    ];
}
