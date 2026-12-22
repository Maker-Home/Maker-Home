<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The entries of the admin home's What's new band, read from `git log` (docs/design.md QUE-1,
 * docs/codingStandards.md Git): one for each commit whose body carries a `Changelog:` trailer, or whose
 * git note carries one, the trailer winning where both do. An entry's text is everything after
 * `Changelog:` to the end of its paragraph, its spaces and line breaks made one space. Its type is the
 * subject's prefix, and its subject the rest; a subject with no known prefix is an update.
 */
final readonly class ChangelogEntries
{
    /** What `git log` is asked to write: each commit after a record separator, its fields apart by a unit separator. */
    public const string FORMAT = '%x1e%h%x1f%ct%x1f%s%x1f%b%x1f%N';

    /** The prefixes a commit's subject carries (docs/codingStandards.md, Git). */
    public const array TYPES = ['New', 'Update', 'Fixed', 'Dev'];

    /** What a commit whose subject carries no known prefix is. */
    private const string UNKNOWN_TYPE = 'Update';

    /**
     * The entries of a `git log` written in {@see FORMAT}, in its order, newest first as git writes them.
     *
     * @param  string  $log  What git wrote.
     * @return list<array{commit: string, committedOn: string, type: string, subject: string, text: string}>
     *                                                                                                       The day is the committer's, in UTC.
     */
    public static function fromLog(string $log): array
    {
        $entries = [];
        foreach (explode("\x1e", $log) as $record) {
            $fields = explode("\x1f", $record, 5);
            if (count($fields) < 5) {
                continue;
            }
            [$commit, $committedAt, $subject, $body, $note] = $fields;
            $text = self::trailer($body) ?? self::trailer($note);
            if ($text === null || ! ctype_digit(trim($committedAt))) {
                continue;
            }
            [$type, $rest] = self::typeOf(trim($subject));
            $entries[] = [
                'commit' => trim($commit),
                'committedOn' => gmdate('Y-m-d', (int) trim($committedAt)),
                'type' => $type,
                'subject' => $rest,
                'text' => $text,
            ];
        }

        return $entries;
    }

    /**
     * The text of a `Changelog:` line and the lines after it to the end of its paragraph.
     *
     * @param  string  $text  A commit's body, or its note.
     * @return ?string Null where no line starts the trailer, or it says nothing.
     */
    private static function trailer(string $text): ?string
    {
        $lines = preg_split('/\R/', $text) ?: [];
        $found = null;
        foreach ($lines as $line) {
            if ($found === null) {
                if (preg_match('/^Changelog:(.*)$/i', $line, $match) === 1) {
                    $found = [$match[1]];
                }

                continue;
            }
            if (trim($line) === '') {
                break;
            }
            $found[] = $line;
        }
        if ($found === null) {
            return null;
        }
        $said = trim((string) preg_replace('/\s+/', ' ', implode(' ', $found)));

        return $said === '' ? null : $said;
    }

    /**
     * A subject's prefix and the rest of it.
     *
     * @param  string  $subject  The commit's subject.
     * @return array{0: string, 1: string}
     */
    private static function typeOf(string $subject): array
    {
        if (preg_match('/^('.implode('|', self::TYPES).'):\s*(.*)$/', $subject, $match) === 1) {
            return [$match[1], $match[2]];
        }

        return [self::UNKNOWN_TYPE, $subject];
    }
}
