<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use Tests\Unit\Contract\Samples\SketchUnsubscribeRequest;

/**
 * Unsubscribe from sketches in one click. A form body, and the link's secret in the query.
 */
final readonly class UnsubscribeSketch
{
    /**
     * Nothing to say.
     *
     * @param  SketchUnsubscribeRequest  $request  The form and the secret.
     */
    public function __invoke(SketchUnsubscribeRequest $request): null
    {
        return null;
    }
}
