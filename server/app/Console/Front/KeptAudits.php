<?php

declare(strict_types=1);

namespace App\Console\Front;

use Psr\Clock\ClockInterface;

/**
 * The reports of the check of the dependencies kept for a day (docs/codingStandards.md, Enforcement and
 * review), so `mh lint` asks the advisory databases once a day and not on every run. The three audits,
 * Composer's of the server's and the frontend's lock files and npm's of the browser tests', are kept under
 * {@see FOLDER}, in a folder named by the hashes of the three lock files, each report as its tool wrote it.
 * A kept report is fresh only while its folder's name is that of the lock files as they are now and it was
 * written less than a day ago; a lock file changed, or a day passed, and the audit asks again. The front is
 * the one decider of freshness: it names the fresh reports to artisan, which reads them as given and never
 * judges their age again, so a day ending between the two never leaves an audit unasked. What a kept report says is judged as a fresh one's is, so one that found an advisory still fails.
 * Keeping a report removes the folders of every other set of lock files.
 */
final readonly class KeptAudits
{
    /** The folder, from the checkout's root, that holds the kept reports. Git ignores it. */
    public const string FOLDER = 'server/'.FeatureRuns::FOLDER.'/dependencies';

    /** Each audit's lock file, from the checkout's root, by the name its report is kept under. */
    public const array LOCK_FILES = [
        'server' => 'server/composer.lock',
        'frontend' => 'referenceFrontend/composer.lock',
        'browserTests' => 'tests/e2e/package-lock.json',
    ];

    /** How long a kept report is read in place of asking, in seconds: a day. */
    public const int FRESH_SECONDS = 86400;

    /** The folder that holds the kept reports, whole. */
    private string $folder;

    /**
     * @param  string  $root  The checkout's root, as the process that reads the reports sees it.
     * @param  ClockInterface  $clock  When it is now, against which a report's age is read.
     */
    public function __construct(
        private string $root,
        private ClockInterface $clock,
    ) {
        $this->folder = $root.'/'.self::FOLDER;
    }

    /**
     * The kept report of an audit, whole, where it was kept for the lock files as they are now less than a
     * day ago; null where there is none.
     *
     * @param  string  $audit  The audit, a key of {@see LOCK_FILES}.
     */
    public function fresh(string $audit): ?string
    {
        $path = $this->pathOf($audit);
        $keptAt = @filemtime($path);
        if ($keptAt === false || $this->clock->now()->getTimestamp() - $keptAt >= self::FRESH_SECONDS) {
            return null;
        }

        return $path;
    }

    /**
     * The text of an audit's report kept for the lock files as they are now, whatever its age: the front
     * alone judges whether it is fresh ({@see fresh()}), and what it found fresh is read as given; null
     * where there is none or it cannot be read.
     *
     * @param  string  $audit  The audit, a key of {@see LOCK_FILES}.
     */
    public function text(string $audit): ?string
    {
        $text = @file_get_contents($this->pathOf($audit));

        return $text === false ? null : $text;
    }

    /**
     * Keep an audit's report for the lock files as they are now, and remove what was kept for any other.
     * Where it cannot be written nothing is kept, and the next run asks again.
     *
     * @param  string  $audit  The audit, a key of {@see LOCK_FILES}.
     * @param  string  $report  The report as its tool wrote it.
     */
    public function keep(string $audit, string $report): void
    {
        $own = $this->folder.'/'.$this->key();
        foreach (glob($this->folder.'/*', GLOB_ONLYDIR) ?: [] as $other) {
            if ($other !== $own) {
                array_map(unlink(...), glob($other.'/*') ?: []);
                @rmdir($other);
            }
        }
        if (! is_dir($own) && ! @mkdir($own, 0775, true) && ! is_dir($own)) {
            return;
        }
        $file = $this->pathOf($audit);
        if (@file_put_contents($file.'.new', $report) !== false) {
            rename($file.'.new', $file);
        }
    }

    /**
     * Where an audit's report is kept for the lock files as they are now, whole.
     *
     * @param  string  $audit  The audit, a key of {@see LOCK_FILES}.
     */
    private function pathOf(string $audit): string
    {
        return $this->folder.'/'.$this->key().'/'.$audit.'.json';
    }

    /**
     * The name of the folder of the lock files as they are now: the hash of their three hashes, a lock file
     * that is not there counted as such.
     */
    private function key(): string
    {
        $hashes = array_map(fn (string $file): string => (string) (@hash_file('sha256', $this->root.'/'.$file) ?: 'none'), self::LOCK_FILES);

        return substr(hash('sha256', implode("\n", $hashes)), 0, 16);
    }
}
