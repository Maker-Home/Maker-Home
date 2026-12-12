<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\OAuthCallback;
use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * Connecting a plugin to its outside system by OAuth (docs/design.md INT-17): one mechanism for every
 * plugin that declares {@see PluginOwnAbility::ConnectsWithOAuth}, naming none.
 *
 * Connect makes a state of one use, keeps its hash for ten minutes tied to the plugin, the caller and the
 * address the caller is sent back to, and asks the plugin where to send the caller. Finishing takes the state
 * back once, by the same caller for the same plugin, and only then hands the plugin what came back, which
 * it exchanges for tokens and keeps as secrets of its own store. The state is never skipped.
 *
 * Every call that may renew the plugin's tokens is made under its connection lock ({@see underLock()}),
 * so two renewals never race: a renewal replaces the refresh token, and the loser of a race would keep one
 * already spent.
 */
final readonly class PluginConnections
{
    /** How long a state may be sent back, in seconds. */
    public const int STATE_SECONDS = 600;

    /** How long a call waits for the connection lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 30.0;

    /**
     * @param  PluginRegistry  $registry  Hands out the plugin's connection.
     * @param  WorkingStore  $working  Where the states are kept.
     * @param  RandomSource  $random  Makes a state.
     * @param  ClockInterface  $clock  The time.
     * @param  NamedLock  $locks  The connection lock.
     * @param  PluginAdministration  $administration  Tells of a change of the plugin's keys.
     * @param  AfterTransactions  $after  Takes a state back once the transaction ends, however it ends.
     */
    public function __construct(
        private PluginRegistry $registry,
        private WorkingStore $working,
        private RandomSource $random,
        private ClockInterface $clock,
        private NamedLock $locks,
        private PluginAdministration $administration,
        private AfterTransactions $after,
    ) {}

    /**
     * The name of a plugin's connection lock.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public static function lockName(int $pluginRecordId): string
    {
        return 'plugins.connection:'.$pluginRecordId;
    }

    /**
     * Run work that may renew a plugin's tokens under its connection lock, held for this connection while
     * the work runs and released after, whether it answers or throws.
     *
     * @template TAnswer
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  \Closure(): (TAnswer|Refusal)  $work  The work.
     * @return TAnswer|Refusal A refusal with code `unavailable` when the lock is held past the wait.
     */
    public function underLock(InstalledPlugin $plugin, \Closure $work): mixed
    {
        if ($plugin->recordId === null) {
            return $work();
        }
        $name = self::lockName($plugin->recordId);
        if (! $this->locks->acquireForSession($name, self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin is busy renewing its connection. Try again shortly.", 'Another call held the plugin\'s connection lock past the wait.');
        }
        try {
            return $work();
        } finally {
            $this->locks->releaseForSession($name);
        }
    }

    /**
     * Start connecting: the address the caller is sent to, to grant access.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $caller  Who connects it: the caller's person id.
     * @param  string  $returnAddress  Where the outside system sends the caller back: an https address
     *                                 its own settings at the company list.
     * @return string|Refusal A refusal with code `notFound` for a plugin that does not connect so,
     *                        `settingsNeeded` while the settings it needs are unset, `unavailable` for a fault.
     */
    public function start(InstalledPlugin $plugin, string $caller, string $returnAddress): string|Refusal
    {
        $connector = $this->registry->oauthConnector($plugin);
        if ($connector instanceof Refusal) {
            return $connector;
        }
        $state = rtrim(strtr(base64_encode($this->random->bytes(32)), '+/', '-_'), '=');
        $now = CarbonImmutable::instance($this->clock->now());
        $this->working->write(WorkingTable::PluginConnectionStates, static fn (Builder $table): int => $table->where('expires_at', '<', $now)->delete());
        $this->working->write(WorkingTable::PluginConnectionStates, static fn (Builder $table): bool => $table->insert([
            'state_hash' => hash('sha256', $state),
            'plugin_id' => $plugin->recordId,
            'caller' => $caller,
            'return_address' => $returnAddress,
            'expires_at' => $now->addSeconds(self::STATE_SECONDS),
            'created_at' => $now,
        ]));

        return $this->underLock($plugin, static fn (): string|Refusal => $connector->authorizationUrl($state, $returnAddress));
    }

    /**
     * Finish connecting with what the outside system sent back: the state is taken back once, and must be
     * this plugin's, this caller's and within its time; the plugin then exchanges the code and keeps its
     * tokens, and the change of its keys is told.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $caller  Who is finishing: the caller's person id.
     * @param  string  $state  The state sent back.
     * @param  string  $code  The code sent back.
     * @param  array<string, string>  $fields  The other fields sent back, by name.
     * @return true|Refusal A refusal with code `connectionStateRefused` for a state that is unknown, used,
     *                      late, or another plugin's or caller's; `unavailable` when the company refused the code.
     */
    public function finish(InstalledPlugin $plugin, string $caller, string $state, #[\SensitiveParameter] string $code, array $fields): true|Refusal
    {
        $connector = $this->registry->oauthConnector($plugin);
        if ($connector instanceof Refusal) {
            return $connector;
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $hash = hash('sha256', $state);
        // Taken back in one statement, so two finishes with one state can never both pass; and again once the
        // transaction ends, however it ends, so a refused finish spends it too.
        $taken = $this->working->returning(WorkingTable::PluginConnectionStates, 'DELETE FROM plugin_connection_states WHERE state_hash = ? RETURNING plugin_id, caller, return_address, expires_at', [$hash]);
        $row = $taken[0] ?? null;
        $this->after->runAfterEnd(function () use ($hash): void {
            $this->working->write(WorkingTable::PluginConnectionStates, static fn (Builder $table): int => $table->where('state_hash', $hash)->delete());
        });
        if ($row === null || (int) $row->plugin_id !== $plugin->recordId || (string) $row->caller !== $caller || CarbonImmutable::parse((string) $row->expires_at)->lessThan($now)) {
            return new Refusal(RefusalCode::ConnectionStateRefused, 'That sign-in at the company has run out or was not started here. Press Connect again.', 'The state is unknown, was used, is past its ten minutes, or belongs to another plugin or caller (INT-17).');
        }
        $callback = new OAuthCallback($code, (string) $row->return_address, $fields);
        $finished = $this->underLock($plugin, static fn (): true|Refusal => $connector->handleCallback($callback));
        if ($finished === true) {
            $this->administration->connectionChanged($plugin, true);
        }

        return $finished;
    }

    /**
     * Disconnect: the plugin revokes its tokens and forgets them, and the change of its keys is told.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return true|Refusal A refusal with code `notFound` for a plugin that does not connect so; a refusal
     *                      the company gave, after the tokens were forgotten all the same.
     */
    public function disconnect(InstalledPlugin $plugin): true|Refusal
    {
        $connector = $this->registry->oauthConnector($plugin);
        if ($connector instanceof Refusal) {
            return $connector;
        }
        $done = $this->underLock($plugin, static fn (): true|Refusal => $connector->disconnect());
        $this->administration->connectionChanged($plugin, false);

        return $done;
    }

    /**
     * Renew a plugin's tokens now, so a renewal value that ends when unused stays alive (QBO-1).
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return true|Refusal A refusal the plugin gave: it must be connected again.
     */
    public function renew(InstalledPlugin $plugin): true|Refusal
    {
        $connector = $this->registry->oauthConnector($plugin);
        if ($connector instanceof Refusal) {
            return $connector;
        }

        return $this->underLock($plugin, static fn (): true|Refusal => $connector->refreshToken());
    }

    /**
     * Whether a plugin that connects by OAuth holds its tokens, from its own store; null for one that does
     * not connect so, or cannot be asked.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function connected(InstalledPlugin $plugin): ?bool
    {
        if (! $plugin->can(PluginOwnAbility::ConnectsWithOAuth)) {
            return null;
        }
        $connector = $this->registry->oauthConnector($plugin);

        return $connector instanceof Refusal ? false : $connector->isConnected();
    }
}
