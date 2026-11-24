<?php

declare(strict_types=1);

namespace App\Support\WebsiteDirectory;

use App\Enums\People\ProfileFieldType;

/**
 * One value a website directory entry shows (docs/design.md DIR-1): the field's key, name and type, and the
 * value its person chose to show, in its type's form.
 */
final readonly class ShownField
{
    /**
     * @param  string  $key  The field's key.
     * @param  string  $name  The field's name.
     * @param  ProfileFieldType  $type  The field's type.
     * @param  string|int|float|bool|list<string>  $value  The person's value, in its type's form.
     */
    public function __construct(
        public string $key,
        public string $name,
        public ProfileFieldType $type,
        public string|int|float|bool|array $value,
    ) {}

    /**
     * The texts a word searched for is matched against: a line of text or a choice as it is, each choice
     * of several, a number and a date in their JSON text. A yes or no is matched by no word.
     *
     * @return list<string>
     */
    public function texts(): array
    {
        return match (true) {
            is_bool($this->value) => [],
            is_array($this->value) => $this->value,
            is_string($this->value) => [$this->value],
            default => [(string) json_encode($this->value)],
        };
    }
}
