<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\WorkingTable;
use App\Models\Purchases\Purchase;
use App\Services\Audit\WorkingStore;
use App\Support\Purchases\KeptSignature;
use App\Support\Purchases\PurchaseDetails;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * What was typed for each purchase still open (PAY-2, SEC-64, LOG-3): one row for an
 * open purchase in the working table `purchase_details`, holding under the keyring the name and email a
 * buyer not on record typed, the type's own typed details, the code as typed and each signature with its
 * moment. It is written only here, is deleted when the purchase is completed or ends unfulfilled, and is
 * purged a set time after the purchase ended, by running out or being canceled, and after any checkout of
 * it could last be paid, unless a charge for it is still not settled: so a payment that arrives late for a
 * purchase that ended finds the buyer's name and address to tell them it is refunded (PAY-24). It is a
 * re-encryptable store, so a retired master key can leave the environment.
 */
final readonly class PurchaseDetailsStore implements ReencryptableStore
{
    /** The name of the keys what was typed is encrypted under. */
    public const string PURPOSE_NAME = 'purchaseDetails';

    /** How a moment is kept: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s.uP';

    /** How many rows are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Encrypts what is kept.
     * @param  LoggerInterface  $log  Says when what is kept for an open purchase cannot be read.
     */
    public function __construct(
        private WorkingStore $working,
        private Keyring $keyring,
        private LoggerInterface $log,
    ) {}

    /**
     * The keys what is kept is encrypted under.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * Keep what was typed for a purchase, in place of what was kept before. Inside the caller's transaction.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  PurchaseDetails  $details  What was typed.
     * @param  \DateTimeInterface  $now  The time now.
     */
    public function keep(Purchase $purchase, #[\SensitiveParameter] PurchaseDetails $details, \DateTimeInterface $now): void
    {
        $encrypted = $this->keyring->encrypt(self::purpose(), self::encode($details));
        $written = $now->format(self::MOMENT_FORMAT);
        $this->working->write(WorkingTable::PurchaseDetails, static function (Builder $table) use ($purchase, $encrypted, $written): void {
            $table->upsert([['purchase_id' => $purchase->id, 'encrypted_details' => $encrypted, 'written_at' => $written]], ['purchase_id'], ['encrypted_details', 'written_at']);
        });
    }

    /**
     * What was typed for a purchase; null once it is deleted or purged.
     *
     * @param  Purchase  $purchase  The purchase.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    public function of(Purchase $purchase): ?PurchaseDetails
    {
        return $this->ofEach([$purchase])[$purchase->id];
    }

    /**
     * What was typed for each of some purchases, as {@see of()} reads it for one, in one statement for them all.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return array<int, ?PurchaseDetails> By the purchase's row key, for each asked; null once deleted or purged.
     *
     * @throws UnreadableSecret When one does not decrypt with the keys this process holds.
     */
    public function ofEach(array $purchases): array
    {
        if ($purchases === []) {
            return [];
        }
        $stored = $this->working->table(WorkingTable::PurchaseDetails)->whereIn('purchase_id', array_map(static fn (Purchase $purchase): int => $purchase->id, $purchases))
            ->pluck('encrypted_details', 'purchase_id')->all();
        $details = [];
        foreach ($purchases as $purchase) {
            $kept = $stored[$purchase->id] ?? null;
            $details[$purchase->id] = is_string($kept) ? self::decode($this->keyring->decrypt(self::purpose(), $kept)) : null;
        }

        return $details;
    }

    /**
     * Whether a purchase still open keeps a signature of one version of an agreement, given before its person is on
     * record and recorded only when the purchase completes (AGR-1, AGR-2): such a version counts as signed, so it is
     * not deleted from under the checkout. A purchase is open while it is not completed, canceled or unfulfilled,
     * and it has not run out, or a checkout of it can still be paid, or a charge of it is unsettled; one that
     * ended so cannot record the signature. Only the open purchases' details are read and decrypted, which
     * are few and short-lived, since what is kept is encrypted and cannot be asked by version in the database. What
     * is kept for an open purchase that does not decrypt with the keys this process holds may hold the signature, so
     * the version counts as signed, with a line in the log, and never fails the call.
     *
     * @param  string  $documentId  The agreement's public id.
     * @param  int  $versionNumber  The version's number.
     * @param  \DateTimeInterface  $now  Now.
     */
    public function signedInOpenPurchase(string $documentId, int $versionNumber, \DateTimeInterface $now): bool
    {
        $moment = $now->format(self::MOMENT_FORMAT);
        $unsettled = [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value];
        $kept = $this->working->table(WorkingTable::PurchaseDetails)
            ->whereIn('purchase_id', static function (Builder $open) use ($moment, $unsettled): void {
                $open->from('purchases')->select('purchases.id')->whereNull('purchases.completed_at')->whereNull('purchases.canceled_at')->whereNull('purchases.unfulfilled_reason')
                    ->where(static function (Builder $running) use ($moment, $unsettled): void {
                        $running->where('purchases.expires_at', '>', $moment)
                            ->orWhereExists(static function (Builder $payable) use ($moment): void {
                                $payable->from('checkouts')->whereColumn('checkouts.purchase_id', 'purchases.id')->whereNull('checkouts.completed_at')
                                    ->whereRaw('coalesce(checkouts.expires_at, purchases.expires_at) >= ?', [$moment]);
                            })
                            ->orWhereExists(static function (Builder $charging) use ($unsettled): void {
                                $charging->from('checkouts')->join('charges', 'charges.public_id', '=', 'checkouts.charge_reference')
                                    ->whereColumn('checkouts.purchase_id', 'purchases.id')->whereIn('charges.state', $unsettled);
                            });
                    });
            })->orderBy('purchase_id')->pluck('encrypted_details', 'purchase_id');
        foreach ($kept as $purchaseId => $stored) {
            try {
                $details = self::decode($this->keyring->decrypt(self::purpose(), (string) $stored));
            } catch (UnreadableSecret) {
                $this->log->warning('What is kept for an open purchase could not be read, so the version is kept as signed', ['purchaseId' => Purchase::query()->whereKey((int) $purchaseId)->value('public_id'), 'documentId' => $documentId, 'versionNumber' => $versionNumber]);

                return true;
            }
            foreach ($details->signatures as $signature) {
                if ($signature->documentId === $documentId && $signature->versionNumber === $versionNumber) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Delete what was typed for a purchase: it is completed or canceled. Inside the caller's transaction.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function delete(Purchase $purchase): void
    {
        $this->working->write(WorkingTable::PurchaseDetails, static fn (Builder $table): int => $table->where('purchase_id', $purchase->id)->delete());
    }

    /**
     * Purge what was typed for each purchase that ended before a moment, by running out or being canceled,
     * whose every checkout not completed could last be paid before it too, and that has no charge still not
     * settled. A checkout whose plugin did not say when it runs out is taken to run out with its purchase.
     *
     * @param  \DateTimeInterface  $before  The moment.
     * @return int How many were purged.
     */
    public function purgeEndedBefore(\DateTimeInterface $before): int
    {
        $moment = $before->format(self::MOMENT_FORMAT);
        $unsettled = [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value];

        return (int) $this->working->write(WorkingTable::PurchaseDetails, static fn (Builder $table): int => $table
            ->whereIn('purchase_id', static function (Builder $ended) use ($moment, $unsettled): void {
                $ended->from('purchases')->select('purchases.id')->whereRaw('coalesce(purchases.canceled_at, purchases.expires_at) < ?', [$moment])
                    ->whereNotExists(static function (Builder $open) use ($unsettled): void {
                        $open->from('checkouts')->join('charges', 'charges.public_id', '=', 'checkouts.charge_reference')
                            ->whereColumn('checkouts.purchase_id', 'purchases.id')->whereIn('charges.state', $unsettled);
                    })
                    ->whereNotExists(static function (Builder $payable) use ($moment): void {
                        $payable->from('checkouts')->whereColumn('checkouts.purchase_id', 'purchases.id')->whereNull('checkouts.completed_at')
                            ->whereRaw('coalesce(checkouts.expires_at, purchases.expires_at) >= ?', [$moment]);
                    });
            })->delete());
    }

    /**
     * Rewrite what is kept for every purchase, a chunk of rows at a time, each read and written back under
     * the keyring: for a database migration that changes a name kept in it (OPS-11), which is the one place
     * an old name of it is read. Inside the caller's transaction.
     *
     * @param  \Closure(array<string, mixed>): ?array<string, mixed>  $rewrite  What is kept for one purchase, as its
     *                                                                          JSON decoded, to what to keep in its
     *                                                                          place; null to leave it as it is.
     * @return int How many were rewritten.
     *
     * @throws UnreadableSecret When one does not decrypt with the keys this process holds.
     * @throws \JsonException When one is not JSON.
     */
    public function rewriteEach(\Closure $rewrite): int
    {
        $rewritten = 0;
        foreach ($this->working->table(WorkingTable::PurchaseDetails)->select(['purchase_id', 'encrypted_details'])->lazyById(self::CHUNK, 'purchase_id') as $row) {
            /** @var object{purchase_id: int|string, encrypted_details: string} $row */
            /** @var array<string, mixed> $kept */
            $kept = json_decode($this->keyring->decrypt(self::purpose(), $row->encrypted_details), true, 512, \JSON_THROW_ON_ERROR);
            $again = $rewrite($kept);
            if ($again === null) {
                continue;
            }
            $encrypted = $this->keyring->encrypt(self::purpose(), json_encode($again, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
            $id = (int) $row->purchase_id;
            $this->working->write(WorkingTable::PurchaseDetails, static fn (Builder $table): int => $table->where('purchase_id', $id)->update(['encrypted_details' => $encrypted]));
            $rewritten++;
        }

        return $rewritten;
    }

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Purchase details waiting';
    }

    /**
     * What is kept under keys other than the current ones, by purchase, a chunk of rows at a time.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        foreach ($this->working->table(WorkingTable::PurchaseDetails)->select(['purchase_id', 'encrypted_details'])->lazyById(self::CHUNK, 'purchase_id') as $row) {
            /** @var object{purchase_id: int|string, encrypted_details: string} $row */
            if ($this->keyring->needsReencryption(self::purpose(), $row->encrypted_details)) {
                yield new StoredSecret((string) $row->purchase_id, StoredSecret::keysOf($row->encrypted_details));
            }
        }
    }

    /**
     * The column what is kept is encrypted in.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [WorkingTable::PurchaseDetails->value.'.encrypted_details'];
    }

    /**
     * It can.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Encrypt what is kept for one purchase again, read under its row's lock, so a deletion meanwhile is
     * not undone.
     *
     * @param  StoredSecret  $secret  A row {@see listUnderOldKeys()} named.
     * @return bool False when nothing is kept for it now, or it is already under the current keys.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $id = (int) $secret->id;
        $kept = $this->working->table(WorkingTable::PurchaseDetails)->where('purchase_id', $id)->lockForUpdate()->value('encrypted_details');
        if (! is_string($kept) || ! $this->keyring->needsReencryption(self::purpose(), $kept)) {
            return false;
        }
        $again = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $kept));
        $this->working->write(WorkingTable::PurchaseDetails, static fn (Builder $table): int => $table->where('purchase_id', $id)->update(['encrypted_details' => $again]));

        return true;
    }

    /**
     * What was typed, as the JSON that is encrypted.
     *
     * @param  PurchaseDetails  $details  What was typed.
     */
    private static function encode(#[\SensitiveParameter] PurchaseDetails $details): string
    {
        return json_encode([
            'name' => $details->name,
            'email' => $details->email,
            'typed' => $details->typed,
            'code' => $details->code,
            'signatures' => array_map(static fn (KeptSignature $signature): array => [
                'documentId' => $signature->documentId,
                'versionNumber' => $signature->versionNumber,
                'attendee' => $signature->attendee,
                'nameAsSigned' => $signature->nameAsSigned,
                'signedAt' => $signature->signedAt->format(self::MOMENT_FORMAT),
            ], $details->signatures),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * What was typed, read back from its JSON.
     *
     * @param  string  $json  The decrypted JSON.
     *
     * @throws \JsonException When it is not in the form this store writes.
     */
    private static function decode(#[\SensitiveParameter] string $json): PurchaseDetails
    {
        /** @var array{name: ?string, email: ?string, typed: array<string, mixed>, code: ?string, signatures: list<array{documentId: string, versionNumber: int, attendee: int, nameAsSigned: string, signedAt: string}>} $read */
        $read = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        $signatures = [];
        foreach ($read['signatures'] as $signature) {
            $at = \DateTimeImmutable::createFromFormat(self::MOMENT_FORMAT, $signature['signedAt']);
            if ($at === false) {
                throw new \JsonException('A kept signature\'s moment is not in the form this store writes.');
            }
            $signatures[] = new KeptSignature($signature['documentId'], $signature['versionNumber'], $signature['attendee'], $signature['nameAsSigned'], $at);
        }

        return new PurchaseDetails($read['name'], $read['email'], $read['typed'], $read['code'], $signatures);
    }
}
