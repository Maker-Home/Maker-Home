<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginText;
use App\Support\Contract\Example;

/**
 * A section of text on a plugin's page (INT-6, CNT-7, SEC-19): the Markdown subset a document is written in,
 * which a frontend reads with its own parser and draws with every value escaped, never as markup. A link
 * is http, https or mailto; a picture or a link to a file is drawn as it was typed.
 */
#[Example(['text' => 'Payouts are read **each night**. See [the company\'s help](https://help.example.org/payouts).'])]
final readonly class PluginTextSection
{
    /**
     * @param  string  $text  The text, in Markdown, at most 5,000 characters.
     */
    public function __construct(
        public string $text,
    ) {}

    /** The answer for a plugin's text. */
    public static function of(PluginText $text): self
    {
        return new self($text->text);
    }
}
