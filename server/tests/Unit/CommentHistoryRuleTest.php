<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\CommentHistoryAllowlist;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `commentHistory` (Tests\Support\Standards\CommentHistoryAllowlist): a comment
 * that says what was is found in a PHP file, in any case, a string is not a comment, and a file in a folder not yet read or the Arduino sketch is not read. The samples are text in
 * strings, never files of the repository.
 */
final class CommentHistoryRuleTest extends TestCase
{
    public function test_a_word_of_what_was_is_found_in_a_comment_in_any_case(): void
    {
        $this->assertSame(['commentHistory'], $this->rules("<?php\n// The check no longer waits for the lock.\n", 'server/public/sample.php'));
        $this->assertSame(['commentHistory'], $this->rules("<?php\n/**\n * PREVIOUSLY the reader kept the key.\n */\n", 'server/public/sample.php'));
    }

    public function test_a_string_is_not_a_comment(): void
    {
        $this->assertSame([], $this->rules("<?php\n\$words = 'It was once a modal.';\n", 'server/public/sample.php'));
    }

    public function test_a_folder_not_yet_read_and_the_sketch_are_not_read(): void
    {
        $this->assertSame([], $this->rules("<?php\n// Formerly a page of its own.\n", CommentHistoryAllowlist::NOT_READ[0].'Sample.php'));
        $this->assertSame([], $this->rules("// Formerly a page of its own.\n", 'referenceReaderArduino/sample.ino'));
    }

    /**
     * The rules a text breaks, of this rule's own type and every other.
     *
     * @param  string  $text  The text.
     * @param  string  $relative  The path it is read as, from the repository's root.
     * @return list<string>
     */
    private function rules(string $text, string $relative): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, (new StandardsChecker('/nowhere'))->checkText($text, $relative));
    }
}
