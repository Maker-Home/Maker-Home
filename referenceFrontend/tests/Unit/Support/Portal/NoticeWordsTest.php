<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Support\Portal\NoticeWords;
use PHPUnit\Framework\TestCase;

/**
 * A notice is named in words from its key.
 */
final class NoticeWordsTest extends TestCase
{
    public function test_a_notice_is_named_in_words_from_its_key(): void
    {
        $this->assertSame('Security: password changed', NoticeWords::name('security.passwordChanged'));
        $this->assertSame('Waitlist place offered', NoticeWords::name('waitlistPlaceOffered'));
    }
}
