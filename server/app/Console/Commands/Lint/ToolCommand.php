<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Command;
use Illuminate\Process\Factory;

/**
 * A part of `mh lint` that runs one checking tool from the server's `vendor/bin` with this PHP, its
 * output shown as it comes, and then the same tool from the frontend's `vendor/bin` over the frontend
 * when there is one ({@see FrontendCheckout}).
 *
 * A frontend tool that boots the frontend app (the code checker does) is given a storage folder and
 * cache files of its own in the temp directory, so it never writes the frontend's package list over
 * the server's in the storage this process was given; the folder is removed afterwards. A tool that
 * does not boot it (Pint) gets none. A run that was killed never reaches its own removal, so each such
 * folder older than a day is removed by the next run that makes one.
 */
abstract class ToolCommand extends Command
{
    /** The variables that point Laravel at its storage and its cache files. */
    private const array STORAGE_VARIABLES = [
        'APP_SERVICES_CACHE' => 'services.php',
        'APP_PACKAGES_CACHE' => 'packages.php',
        'APP_CONFIG_CACHE' => 'config.php',
        'APP_ROUTES_CACHE' => 'routes.php',
        'APP_EVENTS_CACHE' => 'events.php',
    ];

    /** The start of the name of each storage folder made for a frontend tool, in the temp directory. */
    private const string STORAGE_PREFIX = 'mhLintFrontend';

    /** How old a storage folder is before it is a killed run's, longer than any run takes. */
    private const int ABANDONED_AFTER_SECONDS = 86400;

    /**
     * Run the tool in the server's folder.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  list<string>  $arguments  The tool's path under the server folder, then its arguments.
     * @return int The tool's exit code.
     */
    protected function runTool(Factory $processes, array $arguments): int
    {
        return $this->runIn($processes, $this->laravel->basePath(), $arguments, []);
    }

    /**
     * Run the tool in the frontend's folder, with its own packages; nothing when there is no frontend app.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  FrontendCheckout  $frontend  The frontend's folder.
     * @param  list<string>  $arguments  The tool's path under the frontend's folder, then its arguments.
     * @param  bool  $bootsTheApp  Whether the tool boots the frontend app, and so needs a storage of its own.
     * @return int The tool's exit code, success when there is no frontend, or failure when its packages
     *             are not installed.
     */
    protected function runFrontendTool(Factory $processes, FrontendCheckout $frontend, array $arguments, bool $bootsTheApp = false): int
    {
        if (! $frontend->isPresent()) {
            return self::SUCCESS;
        }
        $tool = $arguments[0] ?? '';
        if (! $frontend->hasTool($tool)) {
            $this->error("The frontend has no {$tool}: install its packages (mh test phpunit does, or composer install in referenceFrontend/).");

            return self::FAILURE;
        }
        $this->line('The frontend:');
        if (! $bootsTheApp) {
            return $this->runIn($processes, $frontend->path, $arguments, []);
        }
        self::removeAbandonedStorage();
        $storage = sys_get_temp_dir().'/'.self::STORAGE_PREFIX.bin2hex(random_bytes(6));
        foreach (['app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'bootstrapCache'] as $folder) {
            @mkdir($storage.'/'.$folder, 0700, true);
        }
        $environment = ['LARAVEL_STORAGE_PATH' => $storage];
        foreach (self::STORAGE_VARIABLES as $variableName => $file) {
            $environment[$variableName] = $storage.'/bootstrapCache/'.$file;
        }
        try {
            return $this->runIn($processes, $frontend->path, $arguments, $environment);
        } finally {
            self::removeTree($storage);
        }
    }

    /**
     * Run a tool with this PHP in a folder.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  string  $folder  Where it runs.
     * @param  list<string>  $arguments  The tool's path under the folder, then its arguments.
     * @param  array<string, string>  $environment  Variables to set for it.
     * @return int The tool's exit code.
     */
    private function runIn(Factory $processes, string $folder, array $arguments, array $environment): int
    {
        $pending = $processes->newPendingProcess()->path($folder)->forever();
        if ($environment !== []) {
            $pending = $pending->env($environment);
        }
        $result = $pending->run([PHP_BINARY, ...$arguments], function (string $type, string $output): void {
            $this->output->write($output);
        });

        return (int) $result->exitCode();
    }

    /**
     * Remove the storage folders of runs that were killed before they removed their own.
     */
    private static function removeAbandonedStorage(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::STORAGE_PREFIX.'*', GLOB_ONLYDIR) ?: [] as $folder) {
            $modified = filemtime($folder);
            if ($modified !== false && $modified < time() - self::ABANDONED_AFTER_SECONDS) {
                self::removeTree($folder);
            }
        }
    }

    /**
     * Delete a folder this command made, and everything in it.
     *
     * @param  string  $folder  The folder.
     */
    private static function removeTree(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($folder);
    }
}
