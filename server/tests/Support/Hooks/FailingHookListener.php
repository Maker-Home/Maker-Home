<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\HookListener;
use App\Support\Hooks\HookAnnouncement;

/**
 * A listener that keeps every hook it is given and then throws, on every try.
 */
final readonly class FailingHookListener implements HookListener
{
    /**
     * @param  HookListenerLog  $log  Where it keeps them.
     */
    public function __construct(private HookListenerLog $log) {}

    /**
     * Keep the hook, then fail.
     *
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $this->log->heard[] = ['listener' => self::class, 'hook' => $hook];

        throw new \RuntimeException('The listener was told to fail.');
    }
}
