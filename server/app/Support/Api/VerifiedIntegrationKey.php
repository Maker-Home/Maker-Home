<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\IntegrationKeyVerifier;
use App\Support\PublicId;

/**
 * A live integration key, as {@see IntegrationKeyVerifier} found it: named by its public
 * id, never by the key.
 */
final readonly class VerifiedIntegrationKey
{
    /**
     * @param  PublicId  $id  The key's id. It is not the key.
     */
    public function __construct(public PublicId $id) {}
}
