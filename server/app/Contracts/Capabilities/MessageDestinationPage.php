<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of the chat channels a message transport can manage the members of (docs/design.md SLK-4, D288).
 */
final readonly class MessageDestinationPage
{
    /**
     * @param  list<MessageDestination>  $destinations  The chat channels, in the outside system's order, each once.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws PluginNonsense When an item is not a destination, one is listed twice, or the cursor is not one.
     */
    public function __construct(
        public array $destinations,
        public ?string $nextCursor,
    ) {
        if (! self::isDestinationList($destinations)) {
            throw new PluginNonsense('A page of chat channels holds a list of destinations, each once.');
        }
        if (! MessageDestination::isCursor($nextCursor)) {
            throw new PluginNonsense('A page\'s cursor is 1 to 1,000 printable characters with no space.');
        }
    }

    /**
     * Whether a value a plugin answered is a list of destinations, each once.
     *
     * @param  array<array-key, mixed>  $values  The value.
     */
    private static function isDestinationList(array $values): bool
    {
        if (! array_is_list($values)) {
            return false;
        }
        $seen = [];
        foreach ($values as $value) {
            if (! $value instanceof MessageDestination || isset($seen[$value->id])) {
                return false;
            }
            $seen[$value->id] = true;
        }

        return true;
    }
}
