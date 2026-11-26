<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * One page of the migrations, the newest first by name, each with its deferred steps.
 */
final readonly class MigrationPage
{
    /**
     * @param  list<MigrationEntry>  $items  The migrations on the page.
     * @param  bool  $more  Whether more follow the last of them.
     * @param  int  $whole  How many migrations the list holds under its filters, on every page.
     */
    public function __construct(
        public array $items,
        public bool $more,
        public int $whole,
    ) {}
}
