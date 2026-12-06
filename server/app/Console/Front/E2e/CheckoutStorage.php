<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

use App\Console\Front\FeatureRuns;

/**
 * What stands in the two apps' storage folders of the checkout, `server/storage` and
 * `referenceFrontend/storage`, looked at once: every folder, and every file with its size and the time it
 * was last written.
 *
 * A browser stage keeps both apps' storage in its own temp directory, so a run writes nothing there. The
 * front looks before the stage is built and again once it is down, and a run whose look differs fails
 * ({@see BrowserStage}): a session file, a lock folder or a compiled view written into the checkout would
 * be shared by every run at once, and left behind.
 */
final readonly class CheckoutStorage
{
    /** The storage folders, from the checkout's root. */
    public const array FOLDERS = ['server/storage', 'referenceFrontend/storage'];

    /** The folder the test runs keep their own logs and reports in, which a look passes over ({@see FeatureRuns::FOLDER}). */
    public const string OWN_RUNS = 'server/'.FeatureRuns::FOLDER;

    /**
     * @param  array<string, string>  $entries  Each entry's path from the checkout's root, to `folder` or
     *                                          to a file's size and last write.
     */
    private function __construct(private array $entries) {}

    /**
     * Look at the storage folders of a checkout now. A folder that is not there holds nothing, and the
     * test runs' own folder is passed over: a run beside this one writes its logs there.
     *
     * @param  string  $root  The checkout's root.
     */
    public static function look(string $root): self
    {
        clearstatcache();
        $entries = [];
        foreach (self::FOLDERS as $folder) {
            if (! is_dir($root.'/'.$folder)) {
                continue;
            }
            try {
                $walk = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST,
                );
                foreach ($walk as $entry) {
                    /** @var \SplFileInfo $entry */
                    $path = substr($entry->getPathname(), strlen($root) + 1);
                    if ($path === self::OWN_RUNS || str_starts_with($path, self::OWN_RUNS.'/')) {
                        continue;
                    }
                    $entries[$path] = $entry->isDir() ? 'folder' : $entry->getSize().' bytes at '.$entry->getMTime();
                }
            } catch (\UnexpectedValueException|\RuntimeException) {
                // Part of the tree went away under the walk: what is gone is not there.
            }
        }
        ksort($entries);

        return new self($entries);
    }

    /**
     * What is new, changed or gone now against an earlier look.
     *
     * @param  self  $before  The earlier look.
     * @return list<string> Each such entry's path from the checkout's root, with what happened to it.
     */
    public function changesSince(self $before): array
    {
        $changes = [];
        foreach ($this->entries as $path => $now) {
            $then = $before->entries[$path] ?? null;
            if ($then === null) {
                $changes[] = $path.' (new)';
            } elseif ($then !== $now) {
                $changes[] = $path.' (changed)';
            }
        }
        foreach (array_keys(array_diff_key($before->entries, $this->entries)) as $path) {
            $changes[] = $path.' (gone)';
        }

        return $changes;
    }
}
