<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\SettingWords;
use PHPUnit\Framework\TestCase;

/**
 * A setting's name in words (docs/design.md OPS-16): read from its key, or named here where its key would not
 * say what it does, with the line under it where it has one.
 */
final class SettingWordsTest extends TestCase
{
    public function test_a_key_reads_as_words_and_the_limit_on_the_first_terms_start_is_named_with_its_line(): void
    {
        $this->assertSame('Backup keep count', SettingWords::name('backupKeepCount'));
        $this->assertNull(SettingWords::hint('backupKeepCount'));
        $this->assertSame('First term starts within (days)', SettingWords::name('firstTermStartsWithinDays'));
        $this->assertSame('1 to 365. On a plan that names a course, a new member\'s first term starts this many days after their first day as a member if they have not completed the course by then.', SettingWords::hint('firstTermStartsWithinDays'));
    }
}
