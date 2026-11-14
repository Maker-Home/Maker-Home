<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyState;

/**
 * Where a key stands at one moment (docs/design.md PRM-8, PRM-12, R71): whether it is accepted, what it
 * holds, and whether it has outlived its maker, each derived when asked and none stored.
 */
final readonly class KeyStanding
{
    /**
     * @param  IntegrationKeyState  $state  Whether it is accepted now.
     * @param  list<Permission>  $held  What it holds now; none where it is not working.
     * @param  bool  $outlivesMaker  Whether its maker is gone, suspended, or no longer holds every
     *                               permission it was given.
     */
    public function __construct(
        public IntegrationKeyState $state,
        public array $held,
        public bool $outlivesMaker,
    ) {}
}
