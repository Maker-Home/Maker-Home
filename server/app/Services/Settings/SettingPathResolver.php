<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\PathRecordResolver;
use App\Support\SettingDeclaration;

/**
 * Resolves `settingKey` in a path (docs/design.md OPS-16, SEC-10): a declared setting, by its name. A
 * name no part declares is not found, whether or not a value was once stored under it.
 */
final readonly class SettingPathResolver implements PathRecordResolver
{
    /**
     * @param  SettingsStore  $settings  The settings.
     */
    public function __construct(private SettingsStore $settings) {}

    /**
     * The setting a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?SettingDeclaration
    {
        return $this->settings->declared($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
