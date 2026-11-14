<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordKind;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use Illuminate\Database\Eloquent\Builder;

/**
 * The items of the gone quiet queue (docs/design.md QUE-3, INT-14): each integration key that is
 * expected to call at least every so often and has not, as {@see KeyHealth} answers it from the keys'
 * stamps. A key leaves the queue when it calls again, when it is no longer expected to call, and when
 * it is revoked or has ended. The hook `integration.quiet` announces the same fact; the item does not
 * come from the hook and is not stored.
 */
final readonly class GoneQuiet implements QueueReader
{
    /**
     * @param  KeyHealth  $health  Says which keys are quiet, and when each last called.
     */
    public function __construct(private KeyHealth $health) {}

    /**
     * Every quiet key, since it went quiet: its last call, or its making when it never called, and the
     * time it was expected to call within.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return $this->factsOf(array_values($this->quiet()->orderBy('id')->get()->all()));
    }

    /**
     * How many keys are quiet now.
     */
    #[\Override]
    public function count(): int
    {
        return $this->quiet()->count();
    }

    /**
     * One key, while it is quiet.
     *
     * @param  PublicId  $recordId  The key's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        return $this->factsOf(array_values($this->quiet()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The keys that are quiet now.
     *
     * @return Builder<IntegrationKey>
     */
    private function quiet(): Builder
    {
        return $this->health->whereQuiet(IntegrationKey::query(), true);
    }

    /**
     * The items of some quiet keys.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return list<QueueFact>
     */
    private function factsOf(array $keys): array
    {
        $facts = $this->health->of($keys);
        $items = [];
        foreach ($keys as $key) {
            $from = $facts[$key->id]->lastCalledAt ?? $key->created_at;
            $items[] = new QueueFact(
                QueueRecordKind::IntegrationKey,
                $key->publicId(),
                null,
                $from->addSeconds((int) $key->expected_every_seconds)->toDateTimeImmutable(),
            );
        }

        return $items;
    }
}
