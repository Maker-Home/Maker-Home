<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\Capabilities\MessageDestination as ListedDestination;
use App\Support\Contract\Example;

/**
 * A destination a post may go to, as its message transport names it now (docs/design.md MSG-12): its
 * id, the `destination` of a broadcast's destination, its name, whether it is private, and the most
 * characters its pin holds where the transport keeps an announcement there.
 */
#[Example(['destination' => 'C0123456789', 'name' => 'announcements', 'private' => false, 'pinMaxLength' => 250])]
final readonly class MessageDestination
{
    /**
     * @param  string  $destination  The transport's own id for the destination.
     * @param  string  $name  The name the transport gives it.
     * @param  bool  $private  Whether only its members see it.
     * @param  ?int  $pinMaxLength  The most characters the destination's pin holds in all, what it held before and every announcement added after it; null where the transport keeps no announcement there.
     */
    public function __construct(
        public string $destination,
        public string $name,
        public bool $private,
        public ?int $pinMaxLength,
    ) {}

    /**
     * The answer for a destination a transport listed.
     *
     * @param  ListedDestination  $destination  The destination.
     */
    public static function of(ListedDestination $destination): self
    {
        return new self($destination->id, $destination->name, $destination->private, $destination->descriptionMaxLength);
    }
}
