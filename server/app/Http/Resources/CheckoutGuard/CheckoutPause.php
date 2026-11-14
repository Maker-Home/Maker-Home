<?php

declare(strict_types=1);

namespace App\Http\Resources\CheckoutGuard;

use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Models\CheckoutGuard\CheckoutPause as CheckoutPauseRecord;
use App\Support\PublicId;

/**
 * A pause of public checkout, as the API gives it (docs/design.md SEC-12, SEC-29).
 */
final readonly class CheckoutPause
{
    /**
     * @param  PublicId  $id  The pause's id.
     * @param  CheckoutGuardPauseCause  $cause  What made it.
     * @param  string  $reason  Why, in the words of the admin who paused, or of the guard.
     * @param  \DateTimeInterface  $pausedAt  When it began.
     */
    public function __construct(
        public PublicId $id,
        public CheckoutGuardPauseCause $cause,
        public string $reason,
        public \DateTimeInterface $pausedAt,
    ) {}

    /**
     * The answer for a pause.
     *
     * @param  CheckoutPauseRecord  $pause  The pause, saved.
     */
    public static function of(CheckoutPauseRecord $pause): self
    {
        return new self($pause->publicId(), $pause->cause, $pause->reason, $pause->paused_at);
    }
}
