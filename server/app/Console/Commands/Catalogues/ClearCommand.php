<?php

declare(strict_types=1);

namespace App\Console\Commands\Catalogues;

use App\Support\Api\ResourceFieldCatalogue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * `mh catalogues clear`: remove the server's compiled catalogue ({@see CacheCommand}), as `route:clear`
 * removes the routes. Production then reads every plan from the code until the file is built again.
 *
 *     mh catalogues clear
 */
#[Signature('mh:catalogues:clear')]
#[Description('Remove the compiled catalogue')]
final class ClearCommand extends Command
{
    /**
     * Remove it.
     *
     * @param  Filesystem  $files  Removes the file.
     */
    public function handle(Filesystem $files): int
    {
        $files->delete(ResourceFieldCatalogue::fileOf($this->laravel));
        $this->line('The compiled catalogue is removed.');

        return self::SUCCESS;
    }
}
