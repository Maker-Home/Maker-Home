<?php

declare(strict_types=1);

namespace App\Console\Commands\Providers;

use App\Services\Integrations\ProviderRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh providers waiting`: each provider an admin has given a state it works in that the registry hands
 * to nothing, because it does not fit, with why (docs/design.md INT-12, SEC-25, OPS-6). After an update
 * that is first of all a provider whose folder changed, which waits for an admin to give it its state
 * again. It changes nothing, so it names nobody, and it exits with a failure while any is waiting, so an
 * update or a monitor can run it.
 *
 *     mh providers waiting
 */
#[Signature('mh:providers:waiting')]
#[Description('Show each provider in use that is handed to nothing, and why')]
final class WaitingCommand extends Command
{
    /**
     * List them.
     *
     * @param  ProviderRegistry  $registry  The installed providers.
     */
    public function handle(ProviderRegistry $registry): int
    {
        $waiting = 0;
        foreach ($registry->installed() as $provider) {
            if ($provider->unfit === null || ! $provider->state->isHanded()) {
                continue;
            }
            $waiting++;
            $this->line("{$provider->name()} ({$provider->state->value}): {$provider->unfit}");
        }
        if ($waiting === 0) {
            $this->line('Every provider in use fits and is handed out.');

            return self::SUCCESS;
        }
        $this->error("{$waiting} provider(s) in use are handed to nothing until an admin acts on the reason given.");

        return self::FAILURE;
    }
}
