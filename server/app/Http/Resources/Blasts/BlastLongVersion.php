<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

/**
 * A blast's long version, as the API gives it (docs/design.md MSG-4, D201): the subject and the body an
 * email is made from, as the admin wrote them.
 */
final readonly class BlastLongVersion
{
    /**
     * @param  string  $subject  The subject line, never blank.
     * @param  string  $body  The body, plain text, shown as written.
     */
    public function __construct(
        public string $subject,
        public string $body,
    ) {}
}
