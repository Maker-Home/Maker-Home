<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

use App\Models\Access\AccessRecord;

/**
 * The plugin's rule that refused an access check first (docs/design.md ACC-2 step 8, ACC-13, INT-10): the
 * plugin's name, and the rule's own reason code, none where the rule could not answer.
 */
final readonly class AccessRuleRefusal
{
    /**
     * @param  string  $plugin  The name of the plugin whose rule refused.
     * @param  ?string  $code  The rule's own reason code; null where it could not answer.
     */
    public function __construct(
        public string $plugin,
        public ?string $code,
    ) {}

    /**
     * The rule that refused a check first; null where none did.
     *
     * @param  AccessRecord  $record  The record of the check.
     */
    public static function of(AccessRecord $record): ?self
    {
        return $record->rule_plugin === null ? null : new self($record->rule_plugin, $record->rule_code);
    }
}
