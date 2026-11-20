<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Services\Checkout\ChallengePages;

/**
 * The check a paying page draws while public checkout asks one of its caller (docs/design.md SEC-12,
 * SEC-15), as {@see ChallengePages} read it from the challenge the server gave: the challenge's id, which
 * the answer starts with, the address of the script that draws the widget, the class of the element it is
 * drawn into, the script's function that draws it and the one that removes it, and the widget's options by
 * their own names.
 */
final readonly class ShownChallenge
{
    /**
     * @param  string  $challengeId  The challenge's id, as the server gave it.
     * @param  string  $scriptUrl  The widget's script, an https address.
     * @param  string  $widgetClass  The class of the element the widget is drawn into.
     * @param  string  $renderFunction  The script's function that draws a widget into an element.
     * @param  ?string  $removeFunction  The script's function that removes a widget; null where it has none.
     * @param  array<string, string>  $options  The widget's options, by their own names.
     */
    public function __construct(
        public string $challengeId,
        public string $scriptUrl,
        public string $widgetClass,
        public string $renderFunction,
        public ?string $removeFunction,
        public array $options,
    ) {}

    /**
     * The widget's options as the element declares them: a JSON object of strings.
     */
    public function optionsJson(): string
    {
        return json_encode((object) $this->options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
