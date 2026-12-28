<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\SettingWords;
use PHPUnit\Framework\TestCase;

/**
 * A setting's name in words, read from its key or named here where its key would not say what it does, with the line
 * under it where it has one (OPS-16).
 */
final class SettingWordsTest extends TestCase
{
    public function test_a_key_reads_as_words_and_the_limit_on_the_first_terms_start_is_named_with_its_line(): void
    {
        $this->assertSame('Backup transfer seconds', SettingWords::name('backupTransferSeconds'));
        $this->assertNull(SettingWords::hint('backupTransferSeconds'));
        $this->assertSame('First term starts within (days)', SettingWords::name('firstTermStartsWithinDays'));
        $this->assertSame('0 to 365, 0 for no limit. On a plan that names a program, a new member\'s membership starts this many days after they join if they have not completed the program by then. With no limit, it starts only when they complete it.', SettingWords::hint('firstTermStartsWithinDays'));
    }
}
