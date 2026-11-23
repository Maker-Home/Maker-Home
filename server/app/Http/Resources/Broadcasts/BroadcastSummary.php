<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Models\Broadcasts\Broadcast;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a broadcast to name it (docs/design.md MSG-4, MSG-8): its id and its name.
 */
#[Example(['id' => 'Vb7nQx3MwT8kLp2RsY6dHf', 'name' => 'Open house'])]
final readonly class BroadcastSummary
{
    /**
     * @param  PublicId  $id  The broadcast's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a broadcast.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public static function of(Broadcast $broadcast): self
    {
        return new self($broadcast->publicId(), $broadcast->name);
    }
}
