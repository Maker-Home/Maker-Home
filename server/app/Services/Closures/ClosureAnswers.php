<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Http\Resources\Closures\Closure as ClosureAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Closures\Closure;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * The answers of closures (docs/design.md EVT-27): each with where it stands now and who declared and
 * lifted it, for a page in a fixed number of statements.
 */
final readonly class ClosureAnswers
{
    /**
     * @param  ClosureBook  $closures  Where each stands.
     * @param  IntegrationKeyService  $keys  The id of a key that declared or lifted one.
     */
    public function __construct(
        private ClosureBook $closures,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answers for closures, in the order given.
     *
     * @param  list<Closure>  $closures  The closures.
     * @return list<ClosureAnswer>
     */
    public function of(array $closures): array
    {
        if ($closures === []) {
            return [];
        }
        $keys = [];
        foreach ($closures as $closure) {
            if ($closure->declared_by_person_id !== null) {
                $keys[] = $closure->declared_by_person_id;
            }
            if ($closure->lifted_by_person_id !== null) {
                $keys[] = $closure->lifted_by_person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id');
        $keyIds = $this->keys->publicIdsOf(array_merge(...array_map(static fn (Closure $closure): array => [$closure->declared_by_integration_key_id, $closure->lifted_by_integration_key_id], $closures)));

        return array_map(function (Closure $closure) use ($people, $keyIds): ClosureAnswer {
            $declarer = $closure->declared_by_person_id === null ? null : $people->get($closure->declared_by_person_id);
            $lifter = $closure->lifted_by_person_id === null ? null : $people->get($closure->lifted_by_person_id);

            return new ClosureAnswer(
                $closure->publicId(),
                $closure->starts_at,
                $closure->ends_at,
                $closure->reason,
                $closure->announcement,
                $this->closures->stateOf($closure),
                $declarer instanceof Person ? PersonSummary::of($declarer) : null,
                $closure->declared_by_integration_key_id === null ? null : ($keyIds[$closure->declared_by_integration_key_id] ?? null),
                $closure->created_at,
                $closure->lifted_at,
                $lifter instanceof Person ? PersonSummary::of($lifter) : null,
                $closure->lifted_by_integration_key_id === null ? null : ($keyIds[$closure->lifted_by_integration_key_id] ?? null),
                $closure->reopening_announcement,
            );
        }, $closures);
    }
}
