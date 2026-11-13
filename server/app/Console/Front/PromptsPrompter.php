<?php

declare(strict_types=1);

namespace App\Console\Front;

use function Laravel\Prompts\select;

/**
 * The front's questions through Laravel Prompts, which works without booting Laravel.
 */
final class PromptsPrompter implements Prompter
{
    /**
     * Ask for one of a list with the arrow keys.
     *
     * @param  string  $label  The question.
     * @param  array<string, string>  $options  The value to return, to the line shown.
     * @return string The chosen value.
     */
    #[\Override]
    public function select(string $label, array $options): string
    {
        return (string) select(label: $label, options: $options, scroll: 12);
    }
}
