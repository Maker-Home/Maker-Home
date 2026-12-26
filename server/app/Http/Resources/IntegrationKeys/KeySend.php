<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Hardware\KeySendFailure;
use App\Support\Contract\Example;

/**
 * Whether the piece of hardware a key was sent to took it (HW-4): taken, or why not, with the
 * words a person reads, which say what to do. The key is kept either way.
 */
#[Example(['taken' => true, 'reason' => null, 'message' => null])]
final readonly class KeySend
{
    /**
     * @param  bool  $taken  Whether the piece answered that it took the key.
     * @param  ?KeySendFailure  $reason  Why it did not; null where it did.
     * @param  ?string  $message  What a person reads where it did not, saying what to do; null where it did.
     */
    public function __construct(
        public bool $taken,
        public ?KeySendFailure $reason,
        public ?string $message,
    ) {}

    /**
     * The answer for a send.
     *
     * @param  ?KeySendFailure  $failure  Why the piece did not take the key; null where it did.
     */
    public static function of(?KeySendFailure $failure): self
    {
        return new self($failure === null, $failure, $failure?->words());
    }
}
