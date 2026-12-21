<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The destinations a message transport lists ({@see MessageDestinations}, docs/design.md MSG-12, SLK-1): at
 * most {@see MessageDestinations::MOST_LISTED}, and whether its outside system holds more than were listed.
 */
final readonly class MessageDestinationList
{
    /**
     * @param  list<MessageDestination>  $destinations  The destinations, in the outside system's order, each once.
     * @param  bool  $more  Whether the outside system holds more than were listed.
     *
     * @throws PluginNonsense When the destinations are not a list of destinations.
     */
    public function __construct(
        public array $destinations,
        public bool $more = false,
    ) {
        if (! self::isDestinationList($destinations)) {
            throw new PluginNonsense('A list of destinations holds destinations, in order.');
        }
    }

    /**
     * Whether a value a plugin answered is a list of destinations.
     *
     * @param  array<array-key, mixed>  $values  The value.
     */
    private static function isDestinationList(array $values): bool
    {
        if (! array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! $value instanceof MessageDestination) {
                return false;
            }
        }

        return true;
    }
}
