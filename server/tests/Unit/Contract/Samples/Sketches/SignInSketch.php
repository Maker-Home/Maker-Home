<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Sketches;

use Tests\Unit\Contract\Samples\SignInSketchRequest;

/**
 * Sign in to a sketch. An answer with no body; its body carries secrets.
 */
final readonly class SignInSketch
{
    /**
     * Signed in.
     *
     * @param  SignInSketchRequest  $request  What was typed.
     */
    public function __invoke(SignInSketchRequest $request): null
    {
        return null;
    }
}
