<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Services\Items\ListedItems;
use App\Support\Api\InputIdNames;

/**
 * The Store items a program lists for every session of it (docs/design.md
 * EVT-45), as the operations that make and change them take the list. Its words, said once here, are the
 * words of every operation that takes it.
 */
final class ListedItemFields
{
    /** The field. */
    public const string FIELD = ListedItems::FIELD;

    /** What the list is. */
    public const string WORDS = 'The ids of the Store items that go with it, such as spare blades or the tool used in the class, in the order they are shown, each once, up to 20. Any item can be listed, one the Store shows or one it does not, and listItems kept to it answers them. Listing an item sells nothing and holds nothing. An id that names no item is refused with unknownReference.';

    /** What one id of it is. */
    public const string ID_WORDS = 'An item\'s id.';

    /** What an item's id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD => ['sometimes', 'list', 'max:'.ListedItems::MOST],
            self::FIELD.'.*' => ['string', self::ID_PATTERN, 'distinct'],
        ];
    }

    /**
     * The ids as sent, in order; null where the list was not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     * @return ?list<string>
     */
    public static function of(array $body): ?array
    {
        $sent = $body[self::FIELD] ?? null;

        return is_array($sent) ? array_values(array_map(strval(...), $sent)) : null;
    }
}
