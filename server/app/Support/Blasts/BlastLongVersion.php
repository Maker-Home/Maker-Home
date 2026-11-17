<?php

declare(strict_types=1);

namespace App\Support\Blasts;

/**
 * A blast's long version, which an email carries (docs/design.md MSG-4, D201): a subject line and a body,
 * each as the admin wrote it, plain text.
 */
final readonly class BlastLongVersion
{
    /**
     * @param  string  $subject  The subject line.
     * @param  string  $body  The body.
     */
    public function __construct(
        public string $subject,
        public string $body,
    ) {}
}
