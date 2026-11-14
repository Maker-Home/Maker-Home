<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Api\StandardRefusals;
use App\Support\IntegrationKeys\KeyScreen;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * What integration keys are told to show while they wait (docs/design.md API-22, INT-14, AUD-1, D38): the
 * one place it is set. The whole is replaced in one transaction, under a lock on the key read again
 * inside it, so two settings at once never both act on a key. A revoked key is history and is not
 * changed. Where the words are those already kept nothing is written, so one change is one audit entry,
 * under whoever set it, with the words before and after. No log line holds the words, and no hook is
 * announced for them.
 */
final readonly class KeyScreens
{
    /**
     * @param  ConnectionInterface  $database  The transaction of each setting.
     */
    public function __construct(private ConnectionInterface $database) {}

    /**
     * Tell a key to show this while it waits, in place of what it showed. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  KeyScreen  $screen  What it is to show; nothing set clears it.
     * @return IntegrationKey|Refusal The key as it now stands, or a refusal with code `notFound` for a key
     *                                that is revoked, or gone, by the time it is locked.
     */
    public function set(IntegrationKey $key, KeyScreen $screen): IntegrationKey|Refusal
    {
        return $this->database->transaction(function () use ($key, $screen): IntegrationKey|Refusal {
            $locked = IntegrationKey::query()->whereKey($key->id)->lockForUpdate()->first();
            if ($locked === null || $locked->revoked_at !== null) {
                return StandardRefusals::notFound();
            }
            $locked->showOnScreen($screen);
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $locked;
        });
    }
}
