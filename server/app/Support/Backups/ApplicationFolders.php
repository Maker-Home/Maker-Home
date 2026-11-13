<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * The application's own folders (docs/design.md OPS-34, D180): the checkout the code runs from and
 * Laravel's storage folder. A backup kept inside one of them would be lost with the disk or the
 * deployment it is meant to outlive, so a destination that writes files refuses a folder inside them.
 */
final readonly class ApplicationFolders
{
    /**
     * @param  list<string>  $folders  The folders, as absolute paths.
     */
    public function __construct(public array $folders) {}

    /**
     * The application's folder a path is inside, or null when it is inside none. Both sides are read
     * with links resolved, so a link into the checkout is inside it.
     *
     * @param  string  $path  An absolute path that exists.
     */
    public function holding(string $path): ?string
    {
        $resolved = realpath($path);
        if ($resolved === false) {
            return null;
        }
        foreach ($this->folders as $folder) {
            $own = realpath($folder);
            if ($own !== false && ($resolved === $own || str_starts_with($resolved.'/', rtrim($own, '/').'/'))) {
                return $own;
            }
        }

        return null;
    }
}
