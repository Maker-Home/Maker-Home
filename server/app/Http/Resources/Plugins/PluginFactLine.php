<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginFact;
use App\Enums\Integrations\FactTone;

/**
 * One line about a plugin on its page (docs/design.md R575): a plain label and a value, the moment it is
 * about where it is about one, and a tone where one helps. It never carries a secret.
 */
final readonly class PluginFactLine
{
    /**
     * @param  string  $label  What the line is about, in plain words.
     * @param  string  $value  What is so, in plain words.
     * @param  ?\DateTimeInterface  $at  The moment the line is about, which a screen shows after the value; null for none.
     * @param  ?FactTone  $tone  How it reads; null for plain.
     */
    public function __construct(
        public string $label,
        public string $value,
        public ?\DateTimeInterface $at,
        public ?FactTone $tone,
    ) {}

    /**
     * The line of a fact.
     *
     * @param  PluginFact  $fact  The fact.
     */
    public static function of(PluginFact $fact): self
    {
        return new self($fact->label, $fact->value, $fact->at, $fact->tone);
    }
}
