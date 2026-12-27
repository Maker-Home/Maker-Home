<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginFact as Fact;
use App\Enums\Integrations\PluginTone;
use App\Support\Contract\Example;

/**
 * One fact about a plugin on its page (INT-6): a plain label and a value, the moment it is
 * about where it is about one, and a tone where one helps. It never carries a secret.
 */
#[Example(['label' => 'Last payment', 'value' => 'Took a payment of $45.00', 'at' => '2030-05-04T18:30:00Z', 'tone' => null])]
final readonly class PluginFact
{
    /**
     * @param  string  $label  What the fact is about, in plain words.
     * @param  string  $value  What is so, in plain words.
     * @param  ?\DateTimeInterface  $at  The moment the fact is about, which a screen shows after the value; null for none.
     * @param  ?PluginTone  $tone  How it reads; null for plain.
     */
    public function __construct(
        public string $label,
        public string $value,
        public ?\DateTimeInterface $at,
        public ?PluginTone $tone,
    ) {}

    /** The answer for a fact. */
    public static function of(Fact $fact): self
    {
        return new self($fact->label, $fact->value, $fact->at, $fact->tone);
    }
}
