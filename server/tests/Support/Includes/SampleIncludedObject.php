<?php

declare(strict_types=1);

namespace Tests\Support\Includes;

use App\Support\Contract\Example;

/**
 * A sample object include, given whole: the proof that the mechanism carries objects beside lists.
 */
#[Example(['note' => 'A note.'])]
final readonly class SampleIncludedObject
{
    /**
     * @param  string  $note  A note about the record.
     */
    public function __construct(public string $note) {}
}
