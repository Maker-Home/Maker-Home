<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PluginTone;

/**
 * One fact about a plugin on its page (INT-6): a plain label and a value, a moment where
 * the fact is about one, and a tone where one helps. The plugin itself gives some ({@see PluginStatus}, {@see PluginFacts})
 * and the part that owns its capability gives others. A fact never carries a secret.
 */
final readonly class PluginFact
{
    /** The most characters a label has. */
    public const int LABEL_MAX_LENGTH = 60;

    /** The most characters a value has. */
    public const int VALUE_MAX_LENGTH = 200;

    /** The most lines a plugin gives of itself. */
    public const int MOST_OWN = 6;

    /**
     * @param  string  $label  What the line is about, in plain words, such as "Account".
     * @param  string  $value  What is so, in plain words.
     * @param  ?\DateTimeImmutable  $at  The moment the line is about, which a screen shows in its own way; null for none.
     * @param  ?PluginTone  $tone  How it reads; null for plain.
     *
     * @throws PluginNonsense When the label or the value is empty or too long.
     */
    public function __construct(
        public string $label,
        public string $value,
        public ?\DateTimeImmutable $at = null,
        public ?PluginTone $tone = null,
    ) {
        if (trim($label) === '' || mb_strlen($label) > self::LABEL_MAX_LENGTH) {
            throw new PluginNonsense('A line has a label of at most '.self::LABEL_MAX_LENGTH.' characters.');
        }
        if (trim($value) === '' || mb_strlen($value) > self::VALUE_MAX_LENGTH) {
            throw new PluginNonsense('A line has a value of at most '.self::VALUE_MAX_LENGTH.' characters.');
        }
    }
}
