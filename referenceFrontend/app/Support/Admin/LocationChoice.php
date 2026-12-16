<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\HardwareLocationType;
use App\Support\Ids;

/**
 * Where a form says hardware goes (docs/design.md HW-5): one choice of a list that holds the tools and the
 * areas, sent as the type and the id with a colon between, `tool:…` or `area:…`, and nothing for nowhere.
 */
final readonly class LocationChoice
{
    /**
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public function __construct(
        public HardwareLocationType $type,
        public string $id,
    ) {}

    /**
     * A choice as the form sends it; null for nowhere, or for anything that is not a choice.
     *
     * @param  ?string  $sent  What the form sent.
     */
    public static function parse(?string $sent): ?self
    {
        if ($sent === null || preg_match('/^(tool|area):('.Ids::PATTERN.')$/', $sent, $parts) !== 1) {
            return null;
        }

        return new self(HardwareLocationType::from($parts[1]), $parts[2]);
    }

    /**
     * The value of a choice in the form.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  string  $id  Its id.
     */
    public static function value(HardwareLocationType $type, string $id): string
    {
        return $type->value.':'.$id;
    }
}
