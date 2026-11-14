<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Services\Api\IdempotentAnswerSecrets;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditSensitiveValueSecrets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Removes one stored value that no key this process holds can decrypt, of the two kinds nothing else
 * removes (docs/design.md SEC-64): a value the audit trail keeps apart from an entry, or a kept first
 * answer to an idempotency key. `mh oneoff reencrypt-secrets` lists each value it could not read with its
 * store and id and goes on; such a value is mended by putting back the key it names, and where that key is
 * gone for good, by this.
 *
 * A value that decrypts is refused, and so is an id that names nothing. A kept-apart value is removed
 * through the audit path, as the command line acting for the person named, and its removal is an entry on
 * the record that names the field; the entry it belonged to stays and shows the change without values,
 * as one whose values were removed. A kept answer is working state and is removed through the working
 * store: its key is then free, as one past `idempotencyKeyHours` is.
 *
 *     mh oneoff remove-unreadable-value keptApartValue <value id>                                 What would be removed
 *     mh oneoff remove-unreadable-value keptAnswer <row> --dry-run=no --for=<person id>           Remove it
 */
#[Signature('mh:oneoff:remove-unreadable-value {store : keptApartValue, for a value the audit trail keeps apart, or keptAnswer, for a kept idempotent answer} {valueId : The value, as mh oneoff reencrypt-secrets names it}')]
#[Description('Remove a stored value that no key decrypts')]
final class RemoveUnreadableValueCommand extends OneOffCommand
{
    /** The store of values the audit trail keeps apart, as the command names it. */
    public const string KEPT_APART_VALUE = 'keptApartValue';

    /** The store of kept idempotent answers, as the command names it. */
    public const string KEPT_ANSWER = 'keptAnswer';

    /**
     * @param  AuditSensitiveValueSecrets  $keptApart  The values the audit trail keeps apart.
     * @param  IdempotentAnswerSecrets  $answers  The kept idempotent answers.
     * @param  AuditPath  $auditPath  Removes a kept-apart value with its entry.
     * @param  ConnectionResolverInterface  $connections  The database, for the removal's transaction.
     */
    public function __construct(
        private readonly AuditSensitiveValueSecrets $keptApart,
        private readonly IdempotentAnswerSecrets $answers,
        private readonly AuditPath $auditPath,
        private readonly ConnectionResolverInterface $connections,
    ) {
        parent::__construct();
    }

    /**
     * Find the value, refuse one that reads, show the removal and, when told to, make it.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $store = (string) $this->argument('store');
        $valueId = (string) $this->argument('valueId');
        if (! in_array($store, [self::KEPT_APART_VALUE, self::KEPT_ANSWER], true)) {
            $this->error('The store is '.self::KEPT_APART_VALUE.' or '.self::KEPT_ANSWER.'. Nothing was done.');

            return self::FAILURE;
        }
        $decrypts = $store === self::KEPT_APART_VALUE ? $this->keptApart->decrypts($valueId) : $this->answers->decrypts($valueId);
        if ($decrypts === null) {
            $this->error("No such value in {$store}: {$valueId}. Nothing was done.");

            return self::FAILURE;
        }
        if ($decrypts) {
            $this->error("{$valueId} decrypts with the keys this process holds, and this command removes only a value nothing can read. Nothing was done.");

            return self::FAILURE;
        }
        if (! $this->confirmChanges($run, ['Store', 'Value', 'Change'], [[$store, $valueId, 'removed']])) {
            return self::SUCCESS;
        }
        $removed = $this->connections->connection()->transaction(fn (): bool => $store === self::KEPT_APART_VALUE
            ? $this->auditPath->removeSensitiveValue($valueId)
            : $this->answers->remove($valueId));
        $this->info($removed ? "Removed {$valueId}." : "{$valueId} was gone already.");

        return self::SUCCESS;
    }
}
