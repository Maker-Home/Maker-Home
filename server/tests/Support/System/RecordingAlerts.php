<?php

declare(strict_types=1);

namespace Tests\Support\System;

use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The fake of {@see Alerts}: keeps every alert it is given, refuses when told to, can log an error while
 * it posts, as a transport's fault would, and can let something else happen while a post is with it, as
 * another process does while a transport is slow.
 */
final class RecordingAlerts implements Alerts
{
    /** @var list<array{text: string, idempotencyKey: string}> The alerts posted, in order. */
    public array $posted = [];

    /** @var list<string> The idempotency key of every post tried, refused or not, in order. */
    public array $tried = [];

    /** Whether the next posts are refused. */
    public bool $refusing = false;

    /** A logger to log an error to while posting, as a transport's fault does; null for none. */
    public ?LoggerInterface $faultLog = null;

    /** @var ?\Closure(): void What happens while a post is with the transport, once; null for nothing. */
    public ?\Closure $whilePosting = null;

    /**
     * Keep the alert, or refuse it.
     *
     * @param  string  $text  The alert.
     * @param  string  $idempotencyKey  Its key.
     */
    #[\Override]
    public function post(string $text, string $idempotencyKey): true|Refusal
    {
        $this->faultLog?->error('A fault while posting');
        $whilePosting = $this->whilePosting;
        $this->whilePosting = null;
        if ($whilePosting !== null) {
            $whilePosting();
        }
        $this->tried[] = $idempotencyKey;
        if ($this->refusing) {
            return new Refusal(RefusalCode::Unavailable, 'Not now.', 'The fake was told to refuse.');
        }
        $this->posted[] = ['text' => $text, 'idempotencyKey' => $idempotencyKey];

        return true;
    }
}
