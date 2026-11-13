<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * How the front asks the person at the terminal to choose.
 */
interface Prompter
{
    /**
     * Ask for one of a list.
     *
     * @param  string  $label  The question.
     * @param  array<string, string>  $options  The value to return, to the line shown.
     * @return string The chosen value.
     */
    public function select(string $label, array $options): string;
}
