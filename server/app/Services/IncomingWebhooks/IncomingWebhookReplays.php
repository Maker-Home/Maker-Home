<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Replaying a stored call, and giving up a failed one (docs/design.md OPS-13, INT-9, R213). A replayed
 * call waits again, and the same job as at its arrival is pushed for its record, so a failed call that
 * now succeeds lets the calls it held go on. Processing a call twice has no further effect, so a
 * processed call may be replayed too. A call that was refused is proven again first, by asking its
 * sender back where its plugin can, and is refused again where it cannot. A call of which nothing is
 * kept, refused or cleared by the purge, cannot be replayed: there is nothing to work. Nor can a call
 * whose plugin is switched off, which nothing would work and the purge would never clear: a replay holds
 * the plugin's lock on storing calls, as the door does, and reads the plugin's state under it
 * ({@see PluginAdministration::storingCallsLock()}), so a replay and a switch-off at one moment never
 * leave a call waiting for a plugin that is off.
 *
 * A failed call that will never succeed is given up: it is marked refused, so it holds nothing, the
 * count of a plugin's unfinished calls can reach zero and the plugin can be switched off, and the
 * job for its record is pushed so the calls it held go on. So is a waiting call whose plugin has no
 * address now, off or not fitting, which nothing would ever work, and which would otherwise keep its
 * body for good, and a waiting call whose sender could not be asked in its tries, which the worker never
 * refuses for that (PAY-55). It keeps its body, and names who gave it up, so a proven call given up can still be
 * replayed.
 */
final readonly class IncomingWebhookReplays
{
    /** How long a replay waits for a change of its plugin's state to commit, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  PluginRecords  $records  Names the call's plugin.
     * @param  Dispatcher  $jobs  Pushes the record's job.
     * @param  LoggerInterface  $log  The log.
     * @param  PluginRegistry  $registry  Whether the call's plugin has an address now.
     * @param  ActorContext  $actors  Who gives a call up.
     * @param  NamedLock  $locks  Holds the plugin's lock on storing calls.
     */
    public function __construct(
        private IncomingWebhookRows $rows,
        private PluginRecords $records,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private PluginRegistry $registry,
        private ActorContext $actors,
        private NamedLock $locks,
    ) {}

    /**
     * Replay a call. The caller is inside the operation's transaction.
     *
     * @param  IncomingWebhookRow  $row  The call, read with what is kept of its body.
     * @return IncomingWebhookRow|Refusal The call as it now is: waiting; a refusal with code `callNotKept`
     *                                    for a call of which nothing is kept, `pluginSwitchedOff` for a call
     *                                    whose plugin is off, `unavailable` when the plugin's state is being
     *                                    changed past the wait.
     */
    public function replay(IncomingWebhookRow $row): IncomingWebhookRow|Refusal
    {
        if ($row->body === null) {
            return new Refusal(
                RefusalCode::CallNotKept,
                $row->bodyClearedAt === null ? 'Nothing of this call was kept, since it was refused, so it cannot be played again.' : 'What was kept of this call was cleared once it was done with, so it cannot be played again.',
                'A refused call keeps nothing of its body, and the purge clears what was kept of a call done with.',
            );
        }
        if (! $this->locks->takeForTransaction(PluginAdministration::storingCallsLock($row->pluginRecordId), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be played again just now. Try again shortly.', 'The plugin\'s state was still being changed.');
        }
        if ($this->records->stateNow($row->pluginRecordId)?->isHanded() !== true) {
            return new Refusal(
                RefusalCode::PluginSwitchedOff,
                'The plugin this call is for is switched off, so nothing would work the call. Give the plugin a state it works in first.',
                'A call played again waits for its plugin, and a plugin that is off works no call.',
            );
        }
        $waiting = $this->rows->requeue($row);
        $pluginId = $this->records->publicIds()[$row->pluginRecordId] ?? null;
        if ($pluginId !== null) {
            $this->jobs->dispatch(new WorkIncomingWebhooks($pluginId->value, (string) $waiting->recordKey));
        }
        $this->log->info('Incoming call replayed', ['incomingWebhookId' => $row->publicId->value, 'was' => $row->state->value]);

        return $waiting;
    }

    /**
     * Give up a failed call, a waiting one whose plugin has no address now, or a waiting one whose sender
     * could not be asked in its tries. The caller is inside the
     * operation's transaction, with its actor set.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @return IncomingWebhookRow|Refusal The call as it now is: refused; a refusal with code `notFailed`
     *                                    for a call that has not failed, which is still to be worked or is
     *                                    done with.
     *
     * @throws \LogicException When the call is gone once given up, which inside one transaction it never is.
     */
    public function giveUp(IncomingWebhookRow $row): IncomingWebhookRow|Refusal
    {
        if (! $this->rows->giveUp($row, $this->byWhom(), ! $this->hasAddress($row->pluginRecordId), IncomingWebhookWorker::ASK_BACK_TRIES)) {
            return new Refusal(
                RefusalCode::NotFailed,
                'Only a call that failed, one waiting for a plugin that is off or does not fit, or one waiting for a sender that could not be asked, can be given up.',
                'The call is waiting for a plugin that works it, processed or refused already.',
            );
        }
        $pluginId = $this->records->publicIds()[$row->pluginRecordId] ?? null;
        if ($pluginId !== null && $row->recordKey !== null) {
            $this->jobs->dispatch(new WorkIncomingWebhooks($pluginId->value, $row->recordKey));
        }
        $this->log->info('Incoming call given up', ['incomingWebhookId' => $row->publicId->value, 'was' => $row->state->value]);
        $given = $this->rows->find($row->publicId->value);
        if ($given === null) {
            throw new \LogicException('A call given up inside the transaction is still stored.');
        }

        return $given;
    }

    /**
     * Whether the plugin of a call has an address now, and so works its waiting calls: it is installed,
     * receives calls, fits and is not off.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    private function hasAddress(int $pluginRecordId): bool
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $pluginRecordId) {
                return $plugin->hasAddress();
            }
        }

        return false;
    }

    /**
     * Who gives a call up, in words that follow "Given up by".
     */
    private function byWhom(): string
    {
        $actor = $this->actors->current();

        return match (true) {
            $actor?->personId !== null => "the admin {$actor->personId}",
            $actor?->integrationKeyId !== null => "the integration key {$actor->integrationKeyId}",
            default => 'an admin',
        };
    }
}
