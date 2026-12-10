<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SettingChoice;
use App\Contracts\Capabilities\SettingChoices;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A plugin's lists of choices as the core is handed them (docs/design.md INT-11, INT-17): every call goes
 * through the guard, and an answer of more than {@see SettingChoices::MOST} is nonsense.
 */
final readonly class GuardedSettingChoices implements SettingChoices
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  SettingChoices  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private SettingChoices $inner,
    ) {}

    /**
     * One list's choices, guarded.
     *
     * @param  string  $list  The list.
     * @param  ?string  $search  The words, or null.
     * @return list<SettingChoice>|Refusal
     */
    #[\Override]
    public function choices(string $list, ?string $search): array|Refusal
    {
        return $this->guard->call(
            $this->plugin,
            $this->plugin->manifest->actionPrefix().'.choices',
            fn (): array|Refusal => $this->inner->choices($list, $search),
            static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && count($answer) <= self::MOST
                && array_filter($answer, static fn (mixed $choice): bool => ! $choice instanceof SettingChoice) === [],
        );
    }
}
