<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ChangelogEntries;
use PHPUnit\Framework\TestCase;

/**
 * The entries of the admin home's What's new, read from `git log` as `mh changelog` asks for it
 * (docs/design.md QUE-1, docs/codingStandards.md Git).
 */
final class ChangelogEntriesTest extends TestCase
{
    /** A commit's moment, three in the morning in UTC, still the evening before in the organization's zone. */
    private const int LATE = 1906502400 + 3 * 3600;

    public function test_a_commit_whose_body_carries_the_trailer_is_an_entry_of_its_utc_day_with_its_paragraph_in_one_line_and_its_prefix_split_off(): void
    {
        $log = self::commit('a1a1a1a1a', self::LATE, 'New: the admin home shows what is new', "The band reads one file.\n\nChangelog: The admin home lists\n  the changes of the last thirty days.\n\nSigned-off-by: nobody", '');

        $this->assertSame([[
            'commit' => 'a1a1a1a1a',
            'committedOn' => '2030-06-01',
            'type' => 'New',
            'subject' => 'the admin home shows what is new',
            'text' => 'The admin home lists the changes of the last thirty days.',
        ]], ChangelogEntries::fromLog($log));
    }

    public function test_a_note_marks_a_commit_pushed_without_the_trailer_and_the_trailer_wins_where_both_say(): void
    {
        $log = self::commit('b2b2b2b2b', self::LATE, 'Fixed: a refund of a split payment', 'Only code.', "Changelog: A refund of a split payment goes through.\n")
            .self::commit('c3c3c3c3c', self::LATE - 60, 'Update: the list bar', "Changelog: The list bar keeps its filters.\n", "Changelog: Words of the note.\n");

        $entries = ChangelogEntries::fromLog($log);

        $this->assertSame(['A refund of a split payment goes through.', 'The list bar keeps its filters.'], array_column($entries, 'text'));
        $this->assertSame(['Fixed', 'Update'], array_column($entries, 'type'));
    }

    public function test_a_commit_with_neither_trailer_nor_note_is_no_entry_and_a_dev_commit_that_carries_one_is(): void
    {
        $log = self::commit('d4d4d4d4d', self::LATE, 'Update: a rename', 'Nothing for an admin.', '')
            .self::commit('e5e5e5e5e', self::LATE, 'Dev: the bench', "Changelog: The bench runs on the dev site.\n", '');

        $entries = ChangelogEntries::fromLog($log);

        $this->assertSame(['e5e5e5e5e'], array_column($entries, 'commit'));
        $this->assertSame(['Dev'], array_column($entries, 'type'));
    }

    public function test_a_subject_with_no_known_prefix_is_an_update_with_its_whole_subject(): void
    {
        $entries = ChangelogEntries::fromLog(self::commit('f6f6f6f6f', self::LATE, 'Merge branch', "Changelog: Something.\n", ''));

        $this->assertSame(['Update', 'Merge branch'], [$entries[0]['type'], $entries[0]['subject']]);
    }

    /**
     * One commit as `git log --format=` {@see ChangelogEntries::FORMAT} writes it.
     *
     * @param  string  $commit  Its short hash.
     * @param  int  $committedAt  The committer's moment, in seconds.
     * @param  string  $subject  Its subject.
     * @param  string  $body  Its body.
     * @param  string  $note  Its git note.
     */
    private static function commit(string $commit, int $committedAt, string $subject, string $body, string $note): string
    {
        return "\x1e".$commit."\x1f".$committedAt."\x1f".$subject."\x1f".$body."\x1f".$note."\n";
    }
}
