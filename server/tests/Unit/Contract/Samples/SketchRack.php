<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Contract\AtMost;

/**
 * A rack of sketches: a resource whose lists state their caps, by a number, by a catalogue's count, and by
 * both added up.
 */
final readonly class SketchRack
{
    /** The hooks of a rack. */
    public const array HOOKS = ['left', 'middle', 'right'];

    /**
     * @param  list<string>  $titles  The titles on the rack, three at most.
     * @param  ?list<SketchType>  $types  The types hung, each once; null where none is known.
     * @param  list<string>  $hooks  What hangs on each hook, and one more on the floor.
     * @param  list<string>  $notes  The notes, with no cap.
     */
    public function __construct(
        #[AtMost(3)] public array $titles,
        #[AtMost(SketchType::class)] public ?array $types,
        #[AtMost(1, self::HOOKS)] public array $hooks,
        public array $notes,
    ) {}
}
