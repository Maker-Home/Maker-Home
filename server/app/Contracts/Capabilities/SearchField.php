<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\SearchFieldType;

/**
 * One field of a search collection, as the core declares it (docs/design.md ADM-13): its name, its type,
 * whether the words typed are matched against it, whether a typing mistake in them is forgiven there, and
 * whether an ask may hold a condition on it. A field that is neither searched nor a condition is kept for
 * nothing, and is refused.
 */
final readonly class SearchField
{
    /** The pattern a field's name keeps: lowerCamelCase, so it is a plain name to every engine. */
    public const string NAME_PATTERN = '/^[a-z][A-Za-z0-9]{0,63}\z/';

    /**
     * @param  string  $name  Its name, lowerCamelCase.
     * @param  SearchFieldType  $type  What a document's value for it is.
     * @param  bool  $searched  Whether the words typed are matched against it. Only text and lists of text are.
     * @param  bool  $forgivesTypos  Whether a typing mistake is forgiven in it, by a plugin that declares
     *                               it forgives them; false for an id, which must match whole.
     * @param  bool  $condition  Whether an ask may hold a condition on it.
     *
     * @throws \InvalidArgumentException When the name breaks its pattern, a field that is not text is
     *                                   searched, a mistake is forgiven in a field not searched, or the
     *                                   field is neither searched nor a condition.
     */
    public function __construct(
        public string $name,
        public SearchFieldType $type,
        public bool $searched,
        public bool $forgivesTypos,
        public bool $condition,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException("A search field's name is lowerCamelCase: {$name}.");
        }
        if ($searched && ! in_array($type, [SearchFieldType::Text, SearchFieldType::TextList], true)) {
            throw new \InvalidArgumentException("Only text is searched, and {$name} is {$type->value}.");
        }
        if ($forgivesTypos && ! $searched) {
            throw new \InvalidArgumentException("A mistake is forgiven only in a field that is searched, and {$name} is not.");
        }
        if (! $searched && ! $condition) {
            throw new \InvalidArgumentException("The field {$name} is neither searched nor a condition.");
        }
    }

    /**
     * A field of text matched against the words typed.
     *
     * @param  string  $name  Its name.
     * @param  bool  $forgivesTypos  Whether a mistake is forgiven in it.
     */
    public static function searchedText(string $name, bool $forgivesTypos = true): self
    {
        return new self($name, SearchFieldType::Text, true, $forgivesTypos, false);
    }

    /**
     * A field an ask may hold a condition on, and that is not searched.
     *
     * @param  string  $name  Its name.
     * @param  SearchFieldType  $type  Its type.
     */
    public static function condition(string $name, SearchFieldType $type): self
    {
        return new self($name, $type, false, false, true);
    }
}
