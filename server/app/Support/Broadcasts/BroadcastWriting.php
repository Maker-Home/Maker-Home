<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Services\Broadcasts\BroadcastWords;
use App\Support\Notifications\TransportDestination;

/**
 * A broadcast as an admin writes it (docs/design.md MSG-4, D201): its name, its long version, its short version,
 * the channels it goes by, its mailing lists and the destinations a post goes to. A version not yet
 * written is null.
 */
final readonly class BroadcastWriting
{
    /**
     * The longest short version: a text of it, with the blank line and the stop line it ends with
     * ({@see BroadcastWords::STOP_LINE}), is at most ten parts of a text, the 1,600 characters a text
     * transport takes.
     */
    public const int SHORT_MAX = 1600 - 2 - 24;

    /**
     * @param  string  $name  What it is called.
     * @param  ?BroadcastLongVersion  $longVersion  The subject and body an email carries; null until written.
     * @param  ?string  $shortBody  The short version a text and a post carry; null until written.
     * @param  list<BroadcastChannel>  $channels  The channels it goes by, each once.
     * @param  list<string>  $listIds  The public ids of its mailing lists, each once.
     * @param  list<TransportDestination>  $destinations  The destinations a post goes to.
     */
    public function __construct(
        public string $name,
        public ?BroadcastLongVersion $longVersion,
        public ?string $shortBody,
        public array $channels,
        public array $listIds,
        public array $destinations,
    ) {}
}
