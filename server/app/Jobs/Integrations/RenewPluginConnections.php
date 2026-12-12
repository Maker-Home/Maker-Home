<?php

declare(strict_types=1);

namespace App\Jobs\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginOwnAbility;
use App\Services\Integrations\PluginConnections;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Renews the tokens of every plugin connected by OAuth that holds them (docs/design.md INT-17, QBO-1), so a
 * renewal value that ends when unused, as one company's does after 100 days, is used each week. Each renewal
 * is made under the plugin's connection lock ({@see PluginConnections}), which a run started while another
 * is at work waits for. A refused renewal is logged, and the plugin's page says to connect it again. The
 * integrations part's service provider schedules it weekly; it takes no parameters.
 */
final readonly class RenewPluginConnections implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'integrations.renewPluginConnections';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Renews the sign-in of each plugin connected at its company, so it does not run out unused.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Renew each.
     *
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginConnections  $connections  Renews under the lock.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: the system, where nobody is set, since a renewal writes the plugin's store.
     */
    public function handle(PluginRegistry $registry, PluginConnections $connections, LoggerInterface $log, ActorContext $actors): void
    {
        $renew = static function () use ($registry, $connections, $log): bool {
            foreach ($registry->installed() as $plugin) {
                if (! $plugin->can(PluginOwnAbility::ConnectsWithOAuth) || $plugin->recordId === null || $connections->connected($plugin) !== true) {
                    continue;
                }
                $renewed = $connections->renew($plugin);
                if ($renewed instanceof Refusal) {
                    $log->warning('A plugin\'s sign-in at its company could not be renewed; connect it again', ['plugin' => $plugin->name(), 'code' => $renewed->code->value, 'words' => $renewed->message]);
                }
            }

            return true;
        };
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), $renew);

            return;
        }
        $renew();
    }
}
