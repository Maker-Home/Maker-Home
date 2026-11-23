<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\Capabilities\MessagePlace as Place;
use App\Support\Contract\Example;

/**
 * A shared place a post may go to, as its message transport names it now (docs/design.md MSG-12): its
 * id, the `place` of a broadcast's shared place, its name, and the most characters its persistent part
 * holds where the transport keeps an announcement there.
 */
#[Example(['place' => 'C0123456789', 'name' => 'announcements', 'persistentMost' => 250])]
final readonly class MessagePlace
{
    /**
     * @param  string  $place  The transport's own id for the place.
     * @param  string  $name  The name the transport gives it.
     * @param  ?int  $persistentMost  The most characters the place's persistent part holds in all, what it held before and every announcement added after it; null where the transport keeps no announcement there.
     */
    public function __construct(
        public string $place,
        public string $name,
        public ?int $persistentMost,
    ) {}

    /**
     * The answer for a place a transport listed.
     *
     * @param  Place  $place  The place.
     */
    public static function of(Place $place): self
    {
        return new self($place->place, $place->name, $place->persistentMost);
    }
}
