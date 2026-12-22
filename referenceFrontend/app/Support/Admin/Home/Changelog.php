<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The admin home's What's new band, read from its one file (docs/design.md QUE-1): the changes of the
 * last days whose commit carries a Changelog trailer or note, as `mh changelog` and `mh update` write
 * them from git. The page runs no git and makes no call for it.
 *
 * The file is small, so it is read whole each time. A missing file is no band. A file that cannot be
 * read as the writer writes it is no band either, and is logged once. An entry older than the file's
 * days, as a file left unwritten for a while holds, and an entry whose prefix is not known, are left out.
 */
final readonly class Changelog
{
    /**
     * @param  string  $path  The file.
     * @param  ClockInterface  $clock  The time now, against which an entry is too old.
     * @param  LoggerInterface  $log  Where a file that cannot be read is logged.
     */
    public function __construct(
        private string $path,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The days that hold a change, newest first, each with its changes in the order the band draws them.
     *
     * @return list<ChangelogDay> None where the file is missing, cannot be read, or holds no change.
     */
    public function days(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $file = json_decode((string) @file_get_contents($this->path), true);
        if (! is_array($file) || ! is_int($file['days'] ?? null) || ! is_array($file['entries'] ?? null)) {
            $this->log->warning('The admin home\'s changelog is not drawn: its file is not as mh changelog writes it', ['path' => $this->path]);

            return [];
        }
        $oldest = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->modify('-'.$file['days'].' days')->format('Y-m-d');
        $byDay = [];
        foreach ($file['entries'] as $entry) {
            $day = is_array($entry) ? ($entry['committedOn'] ?? null) : null;
            $type = is_array($entry) ? ($entry['type'] ?? null) : null;
            $text = is_array($entry) ? ($entry['text'] ?? null) : null;
            if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || $day < $oldest
                || ! is_string($type) || ! isset(ChangelogEntry::TYPES[$type]) || ! is_string($text) || trim($text) === '') {
                continue;
            }
            $byDay[$day][$type][] = new ChangelogEntry($type, $text);
        }
        krsort($byDay);
        $days = [];
        foreach ($byDay as $day => $types) {
            $entries = [];
            foreach (array_keys(ChangelogEntry::TYPES) as $type) {
                array_push($entries, ...($types[$type] ?? []));
            }
            $days[] = new ChangelogDay((string) $day, $entries);
        }

        return $days;
    }
}
