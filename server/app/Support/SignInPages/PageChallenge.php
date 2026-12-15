<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

/**
 * The check a sign-in page draws while a step of signing in asks one of its caller (docs/design.md SEC-15):
 * the challenge's id, which the answer starts with, the address of the script that draws the widget, the
 * class of the element it is drawn into, the script's function that draws it and the one that removes it,
 * and the widget's options by their own names. Where the step asks a check and none can be drawn, it holds
 * none, and the page says so and leaves its button switched off.
 */
final readonly class PageChallenge
{
    /** The address of the pages' script that writes the widget's answer into the form. */
    public const string SCRIPT = '/assets/signIn/challenge.js';

    /**
     * @param  ?string  $challengeId  The challenge's id, as the server gave it; null where none can be drawn.
     * @param  string  $scriptUrl  The widget's script, an https address.
     * @param  string  $widgetClass  The class of the element the widget is drawn into.
     * @param  string  $renderFunction  The script's function that draws a widget into an element.
     * @param  ?string  $removeFunction  The script's function that removes a widget; null where it has none.
     * @param  array<string, string>  $options  The widget's options, by their own names.
     */
    public function __construct(
        public ?string $challengeId,
        public string $scriptUrl = '',
        public string $widgetClass = '',
        public string $renderFunction = '',
        public ?string $removeFunction = null,
        public array $options = [],
    ) {}

    /**
     * A check that is asked and cannot be drawn.
     */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * Whether the page draws the widget.
     */
    public function drawn(): bool
    {
        return $this->challengeId !== null;
    }

    /**
     * The widget's options as the element declares them: a JSON object of strings.
     *
     * @throws \JsonException Never: the options are strings.
     */
    public function optionsJson(): string
    {
        return json_encode((object) $this->options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The address of the pages' script for the check, carrying the file's modification time, as the
     * layout does for each stylesheet.
     */
    public static function script(): string
    {
        return self::SCRIPT.'?v='.(int) filemtime(dirname(__DIR__, 3).'/public'.self::SCRIPT);
    }
}
