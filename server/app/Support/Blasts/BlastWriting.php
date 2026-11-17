<?php

declare(strict_types=1);

namespace App\Support\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Support\Notifications\SharedPlace;

/**
 * A blast as an admin writes it (docs/design.md MSG-4, D201): its name, its long version, its short version,
 * the channels it goes by, its mailing lists and the shared places a post goes to. A version not yet
 * written is null.
 */
final readonly class BlastWriting
{
    /**
     * @param  string  $name  What it is called.
     * @param  ?BlastLongVersion  $longVersion  The subject and body an email carries; null until written.
     * @param  ?string  $shortBody  The short version a text and a post carry; null until written.
     * @param  list<BlastChannel>  $channels  The channels it goes by, each once.
     * @param  list<string>  $listIds  The public ids of its mailing lists, each once.
     * @param  list<SharedPlace>  $places  The shared places a post goes to.
     */
    public function __construct(
        public string $name,
        public ?BlastLongVersion $longVersion,
        public ?string $shortBody,
        public array $channels,
        public array $listIds,
        public array $places,
    ) {}
}
