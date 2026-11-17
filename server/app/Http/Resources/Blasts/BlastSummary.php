<?php

declare(strict_types=1);

namespace App\Http\Resources\Blasts;

use App\Models\Blasts\Blast;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a blast to name it (docs/design.md MSG-4, MSG-8): its id and its name.
 */
#[Example(['id' => 'Vb7nQx3MwT8kLp2RsY6dHf', 'name' => 'Open house'])]
final readonly class BlastSummary
{
    /**
     * @param  PublicId  $id  The blast's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a blast.
     *
     * @param  Blast  $blast  The blast.
     */
    public static function of(Blast $blast): self
    {
        return new self($blast->publicId(), $blast->name);
    }
}
