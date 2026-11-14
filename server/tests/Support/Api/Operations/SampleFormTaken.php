<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What a sample one-click answer answers: what it read, for the tests to compare.
 */
final readonly class SampleFormTaken
{
    /**
     * @param  string  $secret  The secret, as the query carried it.
     * @param  string  $answer  The form's one field.
     */
    public function __construct(
        public string $secret,
        public string $answer,
    ) {}
}
