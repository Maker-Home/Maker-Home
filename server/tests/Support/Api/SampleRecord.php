<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Support\PublicId;

/**
 * A record that exists only in the API layer's tests: one person's, with a name and a date of birth.
 */
final readonly class SampleRecord
{
    /**
     * @param  PublicId  $id  Its id, which is also the person's.
     * @param  string  $name  The person's name.
     * @param  string  $dateOfBirth  The day, as ISO 8601.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $dateOfBirth,
    ) {}
}
