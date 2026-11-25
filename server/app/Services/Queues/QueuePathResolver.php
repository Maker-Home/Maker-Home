<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PathRecordResolver;
use App\Enums\Catalogue\QueueKey;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueInPath;

/**
 * Resolves `queueKey` in a path (docs/design.md QUE-1, SEC-10): a declared queue, with what is set on
 * it. A key that is not in the catalogue, or that no part declared, is not found. Whether the caller
 * may reach the queue is the permission function's, asked next: a queue given to none of the caller's
 * roles is answered as not found too.
 */
final readonly class QueuePathResolver implements PathRecordResolver
{
    /**
     * @param  QueueDeclarations  $declarations  The declared queues.
     * @param  QueueSettings  $settings  What is set on each.
     */
    public function __construct(
        private QueueDeclarations $declarations,
        private QueueSettings $settings,
    ) {}

    /**
     * The queue a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?QueueInPath
    {
        $key = QueueKey::tryFrom($value);
        $declaration = $key === null ? null : $this->declarations->find($key);

        return $declaration === null ? null : $this->settings->of($declaration);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function partOf(): ?string
    {
        return null;
    }
}
