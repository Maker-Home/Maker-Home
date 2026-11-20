<?php

declare(strict_types=1);

namespace Tests\Support\Api\ClockWalk;

/**
 * The schemas whose version tag the clock walk does not check yet (docs/design.md API-26, P6): one class
 * in this folder for each folder of resources under `app/Http/Resources`, named as the folder, whose
 * `SCHEMAS` lists the schemas of that folder whose tag moves with the clock today, each waiting for its
 * fields worked out at each read to be marked. The walk skips a schema listed and fails one listed that
 * now holds still, so the table only shrinks.
 */
final class ClockWalkTable
{
    /**
     * Every schema listed, from every folder's class.
     *
     * @return array<string, string> The folder each is listed under, by the schema's name.
     *
     * @throws \LogicException When a class of the folder lists no schemas.
     */
    public static function schemas(): array
    {
        $listed = [];
        foreach (glob(__DIR__.'/*.php') ?: [] as $file) {
            $folder = basename($file, '.php');
            if ($folder === 'ClockWalkTable') {
                continue;
            }
            $class = __NAMESPACE__.'\\'.$folder;
            $schemas = constant($class.'::SCHEMAS');
            if (! is_array($schemas)) {
                throw new \LogicException("{$class} lists no schemas.");
            }
            foreach ($schemas as $schema) {
                $listed[(string) $schema] = $folder;
            }
        }

        return $listed;
    }

    /**
     * Schemas by the folder of resources whose class declares each, one line per folder, for a message
     * that says where each goes.
     *
     * @param  list<string>  $schemas  The schemas' names.
     * @return list<string>
     */
    public static function byFolder(array $schemas): array
    {
        $folders = [];
        foreach (glob(dirname(__DIR__, 4).'/app/Http/Resources/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $folders[lcfirst($file->getBasename('.php'))] = basename($folder);
                }
            }
        }
        $lines = [];
        foreach ($schemas as $schema) {
            $lines[$folders[$schema] ?? 'Unknown'][] = "'{$schema}'";
        }
        ksort($lines);

        return array_map(static fn (string $folder, array $names): string => "{$folder}: ".implode(', ', $names), array_keys($lines), array_values($lines));
    }
}
