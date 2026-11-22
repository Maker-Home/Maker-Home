<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * Take a sample text and do nothing with it but answer its length and digest, so that what the API layer
 * holds of a large body can be measured apart from any operation's own work.
 */
final readonly class TakeSampleText
{
    /**
     * What it read.
     *
     * @param  SampleTextRequest  $request  The text.
     */
    public function __invoke(SampleTextRequest $request): SampleTextTaken
    {
        $text = $request->text();

        return new SampleTextTaken(strlen($text), hash('sha256', $text));
    }
}
