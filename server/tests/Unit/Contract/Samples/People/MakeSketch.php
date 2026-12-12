<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\People;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use Tests\Unit\Contract\Samples\MakeSketchRequest;
use Tests\Unit\Contract\Samples\SketchResource;

/**
 * Make a sketch. A body, an idempotency key, refusals of its own and a status of its own.
 */
final readonly class MakeSketch
{
    /**
     * @param  ReadSketch  $read  Gives the sketch made.
     */
    public function __construct(private ReadSketch $read) {}

    /**
     * Make it, or refuse the title `refuse`.
     *
     * @param  MakeSketchRequest  $request  The input.
     */
    public function __invoke(MakeSketchRequest $request): SketchResource|Refusal
    {
        if ($request->validated('title') === 'refuse') {
            return new Refusal(RefusalCode::UnknownReference, 'No.', 'Refused on purpose.');
        }

        return ($this->read)();
    }
}
