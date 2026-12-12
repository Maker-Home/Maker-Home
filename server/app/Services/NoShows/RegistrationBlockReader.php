<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\RegistrationBlocks;
use App\Enums\NoShows\RegistrationBlockState;
use App\Models\NoShows\RegistrationBlock;

/**
 * The blocks from registering that hold (docs/design.md EVT-21): an approved block holds from its start
 * until its end, the moment of its end counting as over, as a suspension does. Nothing holds while the
 * migration of the no-shows' records is pending.
 */
final readonly class RegistrationBlockReader implements RegistrationBlocks
{
    /**
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     */
    public function __construct(private NoShowsTable $table) {}

    /**
     * For each of some people, the approved block that holds at a moment, the one ending last where
     * several do. The one statement is run for no people too, so a caller that asks about whoever an
     * address is on file for runs the same statements whether anyone is.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, RegistrationBlock> By the row keys of the people a block holds for.
     */
    #[\Override]
    public function getActiveAt(array $personKeys, \DateTimeImmutable $at): array
    {
        if (! $this->table->isThere()) {
            return [];
        }
        $moment = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $holding = [];
        $blocks = RegistrationBlock::query()->whereIn('person_id', array_values(array_unique($personKeys)))
            ->where('state', RegistrationBlockState::Approved->value)
            ->where('starts_at', '<=', $moment)->where('ends_at', '>', $moment)
            ->orderBy('ends_at')->orderBy('id')->get()->all();
        foreach ($blocks as $block) {
            $holding[$block->person_id] = $block;
        }

        return $holding;
    }
}
