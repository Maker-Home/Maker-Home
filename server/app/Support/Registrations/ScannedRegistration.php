<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Access\AccessCredentialType;
use App\Models\Registrations\Registration;

/**
 * The registration of a class a code scanned at its check-in names (EVT-9, POR-12), with the type of code
 * it was. It holds nothing of what was scanned.
 */
final readonly class ScannedRegistration
{
    /**
     * @param  Registration  $registration  The registration of the class, in whatever state it stands.
     * @param  AccessCredentialType  $type  The type of code scanned.
     */
    public function __construct(
        public Registration $registration,
        public AccessCredentialType $type,
    ) {}
}
