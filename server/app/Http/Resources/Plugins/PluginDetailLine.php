<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginDetail;
use App\Enums\Integrations\DetailTone;

/**
 * One line about a plugin on its page (docs/design.md R575): a plain label and a value, the moment it is
 * about where it is about one, and a tone where one helps. It never carries a secret.
 */
final readonly class PluginDetailLine
{
    /**
     * @param  string  $label  What the line is about, in plain words.
     * @param  string  $value  What is so, in plain words.
     * @param  ?\DateTimeInterface  $at  The moment the line is about, which a screen shows after the value; null for none.
     * @param  ?DetailTone  $tone  How it reads; null for plain.
     */
    public function __construct(
        public string $label,
        public string $value,
        public ?\DateTimeInterface $at,
        public ?DetailTone $tone,
    ) {}

    /**
     * The line of a fact.
     *
     * @param  PluginDetail  $fact  The fact.
     */
    public static function of(PluginDetail $fact): self
    {
        return new self($fact->label, $fact->value, $fact->at, $fact->tone);
    }
}
