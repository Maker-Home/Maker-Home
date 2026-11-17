<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

/**
 * A blast as its recipients will get it (docs/design.md MSG-4): a message for each channel it goes by, in
 * their fixed order. Nothing is sent and nothing is kept.
 */
final readonly class BlastPreview
{
    /**
     * @param  list<BlastPreviewMessage>  $messages  Each channel's message.
     */
    public function __construct(
        public array $messages,
    ) {}
}
