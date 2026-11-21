<?php

declare(strict_types=1);

namespace App\Support\Tours;

use App\Services\Tours\ToursTaken;

/**
 * A page's guided tour (docs/design.md POR-21): its name, its version and its steps, in order. A page
 * declares it and draws it with <x-tour>; that the tour was taken is kept by its name and version, with
 * the person ({@see ToursTaken}) and in the browser, so a raised version offers
 * the tour again (public/assets/tour.js). A tour is listed in {@see DeclaredTours}. Nothing of it names a
 * page: the steps name their controls, and each control says it is one with `data-mh-tour-target`.
 *
 *     new Tour('teachingCard', 1, [
 *         new TourStep(null, 'A practice class', 'Nothing you press here is saved, charged or sent.'),
 *         new TourStep('checkIn', 'Check in', 'Press Check in beside a name. Undo takes it back.'),
 *     ])
 */
final readonly class Tour
{
    /** What a tour's name may be: a camelCase word, as the browser keeps it. */
    public const string NAME_PATTERN = '/^[a-z][A-Za-z0-9]*$/';

    /**
     * @param  string  $name  The tour's name, a camelCase word, one for each tour.
     * @param  int  $version  Its version, from 1: raised when the steps change enough to be shown again.
     * @param  list<TourStep>  $steps  Its steps, in the order they are shown; at least one.
     *
     * @throws \LogicException When the name is not a camelCase word, the version is below 1, or there is no step.
     */
    public function __construct(
        public string $name,
        public int $version,
        public array $steps,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \LogicException("A tour's name is a camelCase word: {$name}.");
        }
        if ($version < 1) {
            throw new \LogicException("The tour {$name} has a version from 1.");
        }
        if ($steps === []) {
            throw new \LogicException("The tour {$name} has at least one step.");
        }
    }
}
