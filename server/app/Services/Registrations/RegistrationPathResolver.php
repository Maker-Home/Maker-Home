<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordResolver;
use App\Models\Registrations\Registration;

/**
 * The path parameter `eventRegistrationId` (docs/design.md SEC-10): the registration the id names, which
 * the layer then asks the permission function about as its person's record.
 */
final readonly class RegistrationPathResolver implements PathRecordResolver
{
    /**
     * @param  RegistrationReader  $registrations  The registrations.
     */
    public function __construct(private RegistrationReader $registrations) {}

    /**
     * The registration an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Registration
    {
        return $this->registrations->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
