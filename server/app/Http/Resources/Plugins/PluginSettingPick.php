<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Support\Contract\Example;

/**
 * What one field of an entry of a map of picks is set to (INT-17): a pick, or yes or no.
 */
#[Example(['field' => 'channel', 'on' => null])]
final readonly class PluginSettingPick
{
    /**
     * @param  string  $field  The field's key.
     * @param  ?PluginSettingChoice  $choice  For a choice, what it is picked as; null for a yes or no.
     * @param  ?bool  $on  For a yes or no, its value; null for a choice.
     */
    public function __construct(
        public string $field,
        public ?PluginSettingChoice $choice,
        public ?bool $on,
    ) {}
}
