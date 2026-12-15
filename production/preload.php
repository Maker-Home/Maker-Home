<?php

declare(strict_types=1);

/*
 * The server's PHP-FPM in production runs this once, at its start (opcache.preload, production/opcachePreload.ini):
 * it compiles into PHP's code cache every PHP file of Laravel's framework, so a request includes none of it
 * again.
 * Why: a request otherwise includes some 1,500 class files before its operation runs, most of them the
 * framework's, which changes only with the server's packages. The server's own classes stay on the
 * autoloader: a preloaded file stays in memory until PHP-FPM starts again, whatever its time on disk, and
 * opcache_reset() leaves it alone by design (PHP's preloading RFC, https://wiki.php.net/rfc/preload), so a
 * preloaded class of the server's would keep running its old code after mh update changed it. mh update
 * reloads PHP-FPM gracefully (its USR2 signal, PHP's manual, https://www.php.net/manual/en/install.fpm.php)
 * only where the pull changed the server's packages or this script.
 * Depends on: nothing but PHP's own functions. It reads the checkout, which production mounts read only,
 * and nothing from the environment.
 * Trips a newcomer: nothing here may stop PHP-FPM from starting, so a folder or a file that cannot be read
 * or compiled is skipped and counted, and the one line this writes to the error log (the container's log)
 * says how many. Compiling the folders takes more memory than a request may use, so this run alone is given
 * 512 MB, more than it takes; PHP sets the limit back for the requests. A class whose parent or interface is
 * outside these folders (Symfony's, for one) cannot be linked at the start and stays on the autoloader, as
 * PHP's manual says; PHP warns once for each such class after this script ends, some hundreds of lines at
 * every start, so warnings are left out of this run's log once the counts are written. Development never
 * preloads.
 */

(static function (): void {
    ini_set('memory_limit', '512M');
    $root = dirname(__DIR__).'/server';
    /** @var list<string> $folders The folders preloaded; a test names its own in MAKERHOME_PRELOAD_FOLDERS. */
    $folders = defined('MAKERHOME_PRELOAD_FOLDERS') ? constant('MAKERHOME_PRELOAD_FOLDERS') : [
        $root.'/vendor/laravel/framework/src',
    ];
    $compiled = 0;
    $skipped = 0;

    set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
    try {
        foreach ($folders as $folder) {
            try {
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
                foreach ($files as $file) {
                    if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    try {
                        if ($file->isReadable() && opcache_compile_file($file->getPathname())) {
                            $compiled++;
                        } else {
                            $skipped++;
                        }
                    } catch (Throwable) {
                        $skipped++;
                    }
                }
            } catch (Throwable) {
                $skipped++;
            }
        }
    } finally {
        restore_error_handler();
    }

    error_log("Preloaded the server's classes: {$compiled} files compiled, {$skipped} skipped.");
    error_reporting(error_reporting() & ~E_WARNING);
})();
