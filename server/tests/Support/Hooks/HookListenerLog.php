<?php

declare(strict_types=1);

namespace Tests\Support\Hooks;

use App\Support\Hooks\HookAnnouncement;

/**
 * What the test listeners heard, in order, by listener: bound once in a test's container, so the
 * listeners a worker makes write where the test reads.
 */
final class HookListenerLog
{
    /** @var list<array{listener: string, hook: HookAnnouncement}> */
    public array $heard = [];

    /**
     * The hooks one listener heard.
     *
     * @param  string  $listener  The listener's class.
     * @return list<HookAnnouncement>
     */
    public function of(string $listener): array
    {
        $heard = [];
        foreach ($this->heard as $entry) {
            if ($entry['listener'] === $listener) {
                $heard[] = $entry['hook'];
            }
        }

        return $heard;
    }
}
