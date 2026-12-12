<?php

declare(strict_types=1);

namespace App\Console\Commands\Catalogues;

use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Database\RuntimeEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * `mh catalogues cache`: build the server's compiled catalogue, `catalogues.php` beside the route cache,
 * as `route:cache` builds the routes: the file is removed, then written whole under a temporary name and
 * renamed into place. It holds the answer writer's plan of every resource class's fields
 * ({@see ResourceFieldCatalogue}), code metadata only, exported as a PHP array that the code cache keeps.
 * `mh update` runs it with the routes and views, and going back runs it again on the old code.
 *
 * Only production reads the file. In development and in a test run the catalogue is read from the code
 * as it is, so there the command writes nothing and says so.
 *
 *     mh catalogues cache
 */
#[Signature('mh:catalogues:cache')]
#[Description('Build the compiled catalogue')]
final class CacheCommand extends Command
{
    /**
     * Build it.
     *
     * @param  RuntimeEnvironment  $environment  The environment this process runs in.
     * @param  ResourceFieldCatalogue  $catalogue  Reads each class's plan from its code.
     * @param  Filesystem  $files  Writes the file under a temporary name and renames it.
     */
    public function handle(RuntimeEnvironment $environment, ResourceFieldCatalogue $catalogue, Filesystem $files): int
    {
        if (! $environment->isProduction()) {
            $this->line('The catalogues are read from the code here, so no file is built.');

            return self::SUCCESS;
        }
        $file = ResourceFieldCatalogue::fileOf($this->laravel);
        $files->delete($file);
        $catalogues = [ResourceFieldCatalogue::KEY => $catalogue->compute(ResourceFieldCatalogue::resourceClasses())];
        $files->replace($file, "<?php\n\n// Built by mh catalogues cache from the code; mh catalogues clear removes it.\n\nreturn ".var_export($catalogues, true).";\n");
        $this->line('The compiled catalogue is built.');

        return self::SUCCESS;
    }
}
