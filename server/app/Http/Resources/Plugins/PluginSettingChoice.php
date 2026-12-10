<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\SettingChoice;
use App\Support\Contract\NotARecord;

/**
 * One thing a setting is, or may be, picked as (docs/design.md INT-17): the outside system's id for it and
 * the name it shows.
 */
#[NotARecord('id', 'The id is the outside system\'s own for the thing picked, such as an account of the books, and names no record here.')]
final readonly class PluginSettingChoice
{
    /**
     * @param  string  $id  The outside system's id for it.
     * @param  string  $name  The name it shows.
     */
    public function __construct(
        public string $id,
        public string $name,
    ) {}

    /**
     * The answer for a pick.
     *
     * @param  SettingChoice  $choice  The pick.
     */
    public static function of(SettingChoice $choice): self
    {
        return new self($choice->id, $choice->name);
    }
}
