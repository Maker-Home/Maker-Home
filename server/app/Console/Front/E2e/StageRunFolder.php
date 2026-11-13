<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

/**
 * One browser-test run's folder under `tests/e2e/runs/`, and the two locks its front holds.
 *
 * The folder is the run's own, so two runs never share a file: the stage's holder reports in it
 * ({@see StageStatus}) and keeps its own output there, and Playwright writes the run's report, the
 * evidence of failed tests and `testData.json` there. Its name is twelve hex digits.
 *
 * Each lock is an exclusive `flock`, taken while the folder still has a name that nothing else looks at;
 * the operating system lets both go the moment the front dies, however it dies. Each means one thing:
 *
 * - `run.lock` is held while the run lasts and let go when Playwright has ended ({@see endRun()}). Whoever
 *   can take it knows the run is over or its front is gone: the holder then takes the stage down.
 * - `front.lock` is held until the front has kept the report and removed the folder ({@see remove()}).
 *   Whoever can take it knows nobody will look at the folder again: a later front then removes it
 *   ({@see open()}).
 *
 * The locks work across the container's mount of the checkout, since both sides lock the same file. The
 * runs' folder itself is left in place (git ignores it), so a run starting never races one ending for it.
 */
final class StageRunFolder
{
    /** The lock file held until the folder is removed: the folder is still the front's. */
    public const string LOCK_FILE = 'front.lock';

    /** The lock file held until Playwright has ended: the run is still going. */
    public const string RUN_LOCK_FILE = 'run.lock';

    /** The pattern of a run's name. */
    public const string NAME_PATTERN = '/^[0-9a-f]{12}$/';

    /** The prefix a folder has while it is made and locked, which {@see open()} never removes. */
    private const string STARTING_PREFIX = '.starting-';

    /** The held folder lock; null once let go. */
    private ?\SplFileObject $lock;

    /** The held run lock; null once let go. */
    private ?\SplFileObject $runLock;

    /**
     * @param  string  $name  The run's name.
     * @param  string  $path  The folder.
     * @param  \SplFileObject  $lock  The held folder lock.
     * @param  \SplFileObject  $runLock  The held run lock.
     */
    private function __construct(
        public readonly string $name,
        public readonly string $path,
        \SplFileObject $lock,
        \SplFileObject $runLock,
    ) {
        $this->lock = $lock;
        $this->runLock = $runLock;
    }

    /**
     * Make a run's folder and take its lock, after removing the folders whose fronts are gone.
     *
     * @param  string  $runs  The folder the runs' folders are made in, made when missing.
     *
     * @throws \RuntimeException When the folder cannot be made or locked.
     */
    public static function open(string $runs): self
    {
        if (! is_dir($runs) && ! @mkdir($runs, 0775, true) && ! is_dir($runs)) {
            throw new \RuntimeException('The browser tests could not make '.$runs.'.');
        }
        foreach (glob($runs.'/*', GLOB_ONLYDIR) ?: [] as $folder) {
            if (preg_match(self::NAME_PATTERN, basename($folder)) === 1 && self::frontIsGone($folder)) {
                self::removeTree($folder);
            }
        }
        $name = bin2hex(random_bytes(6));
        $starting = $runs.'/'.self::STARTING_PREFIX.$name;
        if (! @mkdir($starting, 0775)) {
            throw new \RuntimeException('The browser tests could not make the run folder '.$starting.'.');
        }
        $lock = new \SplFileObject($starting.'/'.self::LOCK_FILE, 'c');
        $runLock = new \SplFileObject($starting.'/'.self::RUN_LOCK_FILE, 'c');
        if (! $lock->flock(LOCK_EX | LOCK_NB) || ! $runLock->flock(LOCK_EX | LOCK_NB) || ! @rename($starting, $runs.'/'.$name)) {
            throw new \RuntimeException('The browser tests could not lock the run folder '.$starting.'.');
        }

        return new self($name, $runs.'/'.$name, $lock, $runLock);
    }

    /**
     * Whether the front of a run is done with its folder or is gone: its folder lock can be taken, or the
     * folder is gone. A lock taken here is let go at once.
     *
     * @param  string  $folder  The run's folder.
     */
    public static function frontIsGone(string $folder): bool
    {
        return self::isFree($folder.'/'.self::LOCK_FILE);
    }

    /**
     * Whether a run has ended or its front is gone: its run lock can be taken, or the folder is gone. A
     * lock taken here is let go at once.
     *
     * @param  string  $folder  The run's folder.
     */
    public static function runHasEnded(string $folder): bool
    {
        return self::isFree($folder.'/'.self::RUN_LOCK_FILE);
    }

    /**
     * Whether nobody holds a lock file: it can be locked, or it is not there.
     *
     * @param  string  $file  The lock file.
     */
    private static function isFree(string $file): bool
    {
        if (! is_file($file)) {
            return true;
        }
        try {
            $lock = new \SplFileObject($file, 'r');
        } catch (\RuntimeException) {
            return true;
        }
        if (! $lock->flock(LOCK_EX | LOCK_NB)) {
            return false;
        }
        $lock->flock(LOCK_UN);

        return true;
    }

    /**
     * Let the run lock go, which tells the holder the run has ended. The folder stays the front's until
     * {@see remove()}. Nothing when it was let go already.
     */
    public function endRun(): void
    {
        $this->runLock?->flock(LOCK_UN);
        $this->runLock = null;
    }

    /**
     * Remove the folder with everything in it, and only then let the folder lock go, so no other front
     * removes it while this one still reads it.
     */
    public function remove(): void
    {
        $this->endRun();
        self::removeTree($this->path);
        $this->lock?->flock(LOCK_UN);
        $this->lock = null;
    }

    /**
     * Delete a directory and everything in it; nothing when it is not there.
     *
     * @param  string  $directory  The directory.
     */
    public static function removeTree(string $directory): void
    {
        if (! is_dir($directory) || is_link($directory)) {
            return;
        }
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        } catch (\UnexpectedValueException) {
            // Another process removed part of the tree under the walk; what is left goes below.
        }
        @rmdir($directory);
    }
}
