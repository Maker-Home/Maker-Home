<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;

/**
 * The hook announcer until the hooks part binds its own: there is no outbox to write to, so announcing
 * throws, and a change that announces cannot commit without its hook.
 */
final readonly class RefusingHookAnnouncer implements HookAnnouncer
{
    /**
     * Refused.
     *
     * @param  HookName  $hook  What happened.
     * @param  array<string, string|int|bool|null>  $about  What it is about.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function announce(HookName $hook, array $about): void
    {
        throw new \LogicException("The hook {$hook->value} cannot be announced: no hook announcer is installed.");
    }
}
