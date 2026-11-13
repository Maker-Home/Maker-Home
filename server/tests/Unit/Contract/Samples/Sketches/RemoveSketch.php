<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * Remove a sketch. An answer with no body, or a refusal.
 */
final readonly class RemoveSketch
{
    /**
     * Nothing to say, or that another holds the sketch.
     *
     * @param  string  $sketchId  The sketch.
     */
    public function __invoke(string $sketchId): ?Refusal
    {
        return $sketchId === 'held' ? new Refusal(RefusalCode::TakenByAnother, 'Someone else holds this sketch.', 'The sample refuses a sketch named held.') : null;
    }
}
