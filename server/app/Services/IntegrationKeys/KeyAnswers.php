<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Http\Resources\IntegrationKeys\IntegrationKey as IntegrationKeyAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;
use App\Support\IntegrationKeys\KeyHealthFacts;
use Psr\Clock\ClockInterface;

/**
 * The answers for integration keys (docs/design.md API-22, INT-14, PRM-8, SEC-10, SEC-28): the one place
 * a key's answer is put together for a caller, each fact read once for all the keys of an answer. Its
 * health is {@see KeyHealth}'s, where it stands {@see IntegrationKeyService::standingsOf()}'s, and its
 * recent unusual uses {@see KeyUnusualUses}'. Its maker is named as a person summary, the person kept
 * where they were merged into another record (R73), and only to a caller who may see that person's name:
 * whole or not at all (R129), so no answer about a key brings its maker's record.
 */
final readonly class KeyAnswers
{
    /**
     * @param  IntegrationKeyService  $keys  Where each stands, and who made each.
     * @param  KeyHealth  $health  When each last called and whether it is quiet.
     * @param  KeyUnusualUses  $uses  The recent unusual uses of each.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  ClockInterface  $clock  The moment of the answer, against which a demonstration lasts.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private KeyUnusualUses $uses,
        private NamesShown $names,
        private ClockInterface $clock,
    ) {}

    /**
     * The answer for one key.
     *
     * @param  IntegrationKey  $key  The key, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(IntegrationKey $key, Caller $caller): IntegrationKeyAnswer
    {
        return $this->of([$key], $caller)[0];
    }

    /**
     * The answers for some keys, in their order.
     *
     * @param  list<IntegrationKey>  $keys  The keys, saved.
     * @param  Caller  $caller  Who is asking.
     * @return list<IntegrationKeyAnswer>
     */
    public function of(array $keys, Caller $caller): array
    {
        $health = $this->health->of($keys);
        $makers = $this->keys->makersOf($keys);
        $standings = $this->keys->standingsOf($keys, $makers);
        $uses = $this->uses->of($keys);
        $shown = $this->names->for($caller);
        $now = $this->clock->now();
        $answers = [];
        foreach ($keys as $key) {
            $maker = $makers[$key->id];
            $answers[] = IntegrationKeyAnswer::of(
                $key,
                $health[$key->id] ?? new KeyHealthFacts(null, false),
                $standings[$key->id],
                $maker !== null && $shown($maker) ? PersonSummary::of($maker) : null,
                $uses[$key->id],
                $now,
            );
        }

        return $answers;
    }
}
