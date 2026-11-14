<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\IntegrationKeys\KeyScreen;

/**
 * What an integration key is told to show while it waits (docs/design.md API-22, INT-14, D38), as an
 * admin typed it: a layout's name and its named values. Always there: an empty layout with no values is
 * nothing set, and the thing behind the key shows its own words. The server knows no layout and reads
 * no value; the words are the organization's, never a person's and never a credential.
 */
final readonly class IntegrationKeyScreen
{
    /**
     * @param  string  $layout  The name of the layout to show: empty, or a letter followed by letters and digits, at most 32 of them. Empty where an admin set nothing. The thing behind the key knows its layouts, and shows its plain one for a name it does not know.
     * @param  array<string, string>  $values  At most eight named lines of plain text, each of 1 to 100 characters, in the order the admin gave them. A value the layout does not know is ignored, and one it misses is blank. Never a list and never markup.
     */
    public function __construct(
        public string $layout,
        public array $values,
    ) {}

    /**
     * The answer for what a key shows.
     *
     * @param  KeyScreen  $screen  What it shows.
     */
    public static function of(KeyScreen $screen): self
    {
        return new self($screen->layout, $screen->values);
    }
}
