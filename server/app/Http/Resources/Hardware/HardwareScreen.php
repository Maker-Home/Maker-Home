<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Contract\Example;
use App\Support\Hardware\Screen;

/**
 * What a piece of hardware is told to show while it waits (HW-9, INT-14), as an admin
 * typed it: a layout's name and its named values, or a web page address. Always there: an empty
 * layout with no values and no address is nothing set, and the hardware shows its own words. The server knows no layout and reads
 * no value; the words are the organization's, never a person's and never a credential.
 */
#[Example(['layout' => 'welcome', 'values' => ['headline' => 'Welcome to the shop'], 'url' => null])]
final readonly class HardwareScreen
{
    /**
     * @param  string  $layout  The name of the layout to show: empty, or a letter followed by letters and digits, at most 32 of them. Empty where an admin set nothing. The hardware knows its layouts, and shows its plain one for a name it does not know.
     * @param  array<string, string>  $values  At most eight named lines of plain text, each of 1 to 100 characters, in the order the admin gave them. A value the layout does not know is ignored, and one it misses is blank. Never a list and never markup.
     * @param  ?string  $url  The web page to show in place of a layout, an absolute https address of at most 2,048 characters, with layout empty; null for none.
     */
    public function __construct(
        public string $layout,
        public array $values,
        public ?string $url,
    ) {}

    /**
     * The answer for what a piece shows.
     */
    public static function of(Screen $screen): self
    {
        return new self($screen->layout, $screen->values, $screen->url);
    }
}
