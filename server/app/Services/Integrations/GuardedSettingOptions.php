<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SettingChoice;
use App\Contracts\Capabilities\SettingOptions;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A plugin's lists of choices as the core is handed them (docs/design.md INT-11, INT-17): every call goes
 * through the guard, and an answer of more than {@see SettingOptions::MOST} is nonsense.
 */
final readonly class GuardedSettingOptions implements SettingOptions
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  SettingOptions  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private SettingOptions $inner,
    ) {}

    /**
     * One list's options, guarded.
     *
     * @param  string  $list  The list.
     * @param  ?string  $search  The words, or null.
     * @return list<SettingChoice>|Refusal
     */
    #[\Override]
    public function listOptions(string $list, ?string $search): array|Refusal
    {
        return $this->guard->call(
            $this->plugin,
            $this->plugin->manifest->actionPrefix().'.choices',
            fn (): array|Refusal => $this->inner->listOptions($list, $search),
            static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && count($answer) <= self::MOST
                && array_filter($answer, static fn (mixed $choice): bool => ! $choice instanceof SettingChoice) === [],
        );
    }
}
