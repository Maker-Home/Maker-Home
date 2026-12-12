<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Models\People\Person;
use App\Services\Api\IdempotentResponseSecrets;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Services\Settings\KeyReplacementAdmins;
use App\Support\Settings\KeptValueReading;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes one stored value that no key this process holds can decrypt, of the two types nothing else
 * removes (docs/design.md SEC-64): a value the audit trail keeps apart from an entry, or a kept first
 * answer to an idempotency key. `mh oneoff reencrypt-secrets` lists each value it could not read with its
 * store and id and goes on; such a value is mended by putting back the key it names, and only where that
 * key is gone for good, by this.
 *
 * A value that decrypts is refused, and so is an id that names nothing. So is a value under a master key
 * this process does not hold, naming the version to put back: from a container made before the
 * environment changed, a value the sealed copy still reads, or one a newer key made, looks the same as one
 * whose key is lost. It is removed only when the operator says that key is lost, `--key-lost=<version>`,
 * with the version it names. The confirm shows why the value does not read, the record and the field it
 * belongs to. The removal decides again under the lock the value is encrypted again under, inside the
 * removal's transaction, and is refused when what it reads then differs from what was shown.
 *
 * The person the removal is made for holds the global admin permission, as for the run that encrypts
 * again. A kept-apart value is removed through the audit path, as the command line acting for the person
 * named, and its removal is an entry on the record that names the field; the entry it belonged to stays
 * and shows the change without values, as one whose values were removed. A kept answer is working state
 * and is removed through the working store, with a line in the log naming the row, its operation and the
 * person named: its key is then free, as one past `idempotencyKeyHours` is.
 *
 *     mh oneoff remove-unreadable-value keptApartValue <value id>                                 What would be removed
 *     mh oneoff remove-unreadable-value storedResponse <row> --dry-run=no --for=<person id>           Remove it
 *     mh oneoff remove-unreadable-value storedResponse <row> --key-lost=6 --dry-run=no --for=<id>     Remove one under master key 6, lost for good
 */
#[Signature('mh:oneoff:remove-unreadable-value {store : keptApartValue, for a value the audit trail keeps apart, or storedResponse, for a kept idempotent answer} {valueId : The value, as mh oneoff reencrypt-secrets names it} {--key-lost= : The version of the master key the value names, said to be lost for good, for a value under a key this process does not hold}')]
#[Description('Remove a stored value that no key decrypts')]
final class RemoveUnreadableValueCommand extends OneOffCommand
{
    /** The store of values the audit trail keeps apart, as the command names it. */
    public const string KEPT_APART_VALUE = 'keptApartValue';

    /** The store of kept idempotent answers, as the command names it. */
    public const string STORED_RESPONSE = 'storedResponse';

    /**
     * @param  AuditSensitiveValueSecrets  $keptApart  The values the audit trail keeps apart.
     * @param  IdempotentResponseSecrets  $answers  The kept idempotent answers.
     * @param  AuditPath  $auditPath  Removes a kept-apart value with its entry.
     * @param  ConnectionResolverInterface  $connections  The database, for the removal's transaction.
     * @param  KeyReplacementAdmins  $admins  Whom a removal may be made for: a system admin.
     * @param  LoggerInterface  $log  Where a kept answer's removal is recorded.
     */
    public function __construct(
        private readonly AuditSensitiveValueSecrets $keptApart,
        private readonly IdempotentResponseSecrets $answers,
        private readonly AuditPath $auditPath,
        private readonly ConnectionResolverInterface $connections,
        private readonly KeyReplacementAdmins $admins,
        private readonly LoggerInterface $log,
    ) {
        parent::__construct();
    }

    /**
     * Refuse to remove for a person who is not a system admin, as the run that encrypts again does.
     *
     * @param  Person  $person  The person named with `--for`.
     */
    #[\Override]
    protected function refuseFor(Person $person): ?string
    {
        return $this->admins->refusalFor($person);
    }

    /**
     * Find the value, refuse one that reads or whose key may only be missing here, show the removal and,
     * when told to, make it.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $store = (string) $this->argument('store');
        $valueId = (string) $this->argument('valueId');
        if (! in_array($store, [self::KEPT_APART_VALUE, self::STORED_RESPONSE], true)) {
            $this->error('The store is '.self::KEPT_APART_VALUE.' or '.self::STORED_RESPONSE.'. Nothing was done.');

            return self::FAILURE;
        }
        $keyLostOption = $this->option('key-lost');
        $keyLost = is_string($keyLostOption) && $keyLostOption !== '' ? $keyLostOption : null;
        if ($keyLost !== null && preg_match('/^[1-9][0-9]*$/', $keyLost) !== 1) {
            $this->error("--key-lost is the version of a master key, the number before its colon; '{$keyLost}' is not one. Nothing was done.");

            return self::FAILURE;
        }
        $reading = $this->read($store, $valueId, false);
        $refused = $this->refusal($store, $valueId, $reading, $keyLost === null ? null : (int) $keyLost);
        if ($refused !== null || $reading === null) {
            $this->error(($refused ?? "No such value in {$store}: {$valueId}.").' Nothing was done.');

            return self::FAILURE;
        }
        if (! $this->confirmChanges($run, ['Store', 'Value', 'Of', 'Field', 'Reason it does not read', 'Change'], [[$store, $valueId, $reading->record, $reading->field, (string) $reading->notRead, 'removed']])) {
            return self::SUCCESS;
        }
        $removed = $this->connections->connection()->transaction(function () use ($store, $valueId, $reading): bool|string {
            $again = $this->read($store, $valueId, true);
            if ($again === null) {
                return false;
            }
            if (! $reading->sameAs($again)) {
                return "{$valueId} reads otherwise now than it did when it was shown: run this again to see it as it is.";
            }

            return $store === self::KEPT_APART_VALUE ? $this->auditPath->removeSensitiveValue($valueId) : $this->answers->remove($valueId);
        });
        if (is_string($removed)) {
            $this->error($removed.' Nothing was done.');

            return self::FAILURE;
        }
        if ($removed && $store === self::STORED_RESPONSE) {
            $this->log->info('A kept answer no key decrypts was removed', ['storedResponse' => $valueId, 'operationId' => $reading->record, 'forPersonId' => $run->forPerson?->value]);
        }
        $this->info($removed ? "Removed {$valueId}." : "{$valueId} was gone already.");

        return self::SUCCESS;
    }

    /**
     * How a value of one of the two stores reads.
     *
     * @param  string  $store  The store, as the command names it.
     * @param  string  $valueId  The value.
     * @param  bool  $locked  Whether to read it under its lock, inside the removal's transaction.
     * @return ?KeptValueReading Null when there is no such value.
     *
     * @throws \RuntimeException When the lock is not taken in the time it is waited for.
     */
    private function read(string $store, string $valueId, bool $locked): ?KeptValueReading
    {
        return $store === self::KEPT_APART_VALUE ? $this->keptApart->read($valueId, $locked) : $this->answers->read($valueId, $locked);
    }

    /**
     * Why a value is not removed: it decrypts, or it is under a master key this process does not hold and
     * the operator has not said that key, by its version, is lost.
     *
     * @param  string  $store  The store, as the command names it.
     * @param  string  $valueId  The value.
     * @param  ?KeptValueReading  $reading  How it reads; null when there is none.
     * @param  ?int  $keyLost  The version said to be lost, or null.
     * @return ?string The reason, ending in a full stop; null to remove it.
     */
    private function refusal(string $store, string $valueId, ?KeptValueReading $reading, ?int $keyLost): ?string
    {
        if ($reading === null) {
            return "No such value in {$store}: {$valueId}.";
        }
        if ($reading->notRead === null) {
            return "{$valueId} decrypts with the keys this process holds, and this command removes only a value nothing can read.";
        }
        if ($reading->underAKeyNotHeld() && $keyLost !== $reading->masterVersion) {
            return "{$valueId} is under master key version {$reading->masterVersion}, which this process does not hold, so it may read once that key is back: put it in MH_ENCRYPTION_KEY_PREVIOUS, make every server process again (config/app.php step 2) and run mh oneoff reencrypt-secrets. "
                ."Only where that key is permanently lost, run this again with --key-lost={$reading->masterVersion}.";
        }
        if ($keyLost !== null && ! $reading->underAKeyNotHeld()) {
            return "{$valueId} is not under a master key this process lacks, so --key-lost names nothing here; run this again without it.";
        }

        return null;
    }
}
