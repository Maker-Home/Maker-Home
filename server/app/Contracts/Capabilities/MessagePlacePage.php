<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of the places a message transport can keep the members of (docs/design.md SLK-4, D288).
 */
final readonly class MessagePlacePage
{
    /**
     * @param  list<MessagePlace>  $places  The places, in the outside system's order, each once.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws PluginNonsense When an item is not a place, a place is listed twice, or the cursor is not one.
     */
    public function __construct(
        public array $places,
        public ?string $nextCursor,
    ) {
        if (! self::isPlaceList($places)) {
            throw new PluginNonsense('A page of places holds a list of places, each once.');
        }
        if (! MessagePlace::isCursor($nextCursor)) {
            throw new PluginNonsense('A page\'s cursor is 1 to 1,000 printable characters with no space.');
        }
    }

    /**
     * Whether a value a plugin answered is a list of places, each once.
     *
     * @param  array<array-key, mixed>  $values  The value.
     */
    private static function isPlaceList(array $values): bool
    {
        if (! array_is_list($values)) {
            return false;
        }
        $seen = [];
        foreach ($values as $value) {
            if (! $value instanceof MessagePlace || isset($seen[$value->place])) {
                return false;
            }
            $seen[$value->place] = true;
        }

        return true;
    }
}
