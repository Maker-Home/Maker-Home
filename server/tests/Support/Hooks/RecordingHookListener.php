<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Contracts\Hooks\HookListener;
use App\Support\Hooks\HookAnnouncement;

/**
 * A listener that keeps every hook it is given.
 */
final readonly class RecordingHookListener implements HookListener
{
    /**
     * @param  HookListenerLog  $log  Where it keeps them.
     */
    public function __construct(private HookListenerLog $log) {}

    /**
     * Keep the hook.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $this->log->heard[] = ['listener' => self::class, 'hook' => $hook];
    }
}
