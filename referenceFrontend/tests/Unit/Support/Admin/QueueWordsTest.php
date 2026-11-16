<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\QueueKey;
use App\Support\Admin\QueueWords;
use PHPUnit\Framework\TestCase;

final class QueueWordsTest extends TestCase
{
    public function test_a_queue_reads_its_words_for_one_item_and_for_several(): void
    {
        $this->assertSame('Member under 18 has no guardian', QueueWords::title(QueueKey::GuardianMissing, 1));
        $this->assertSame('Members under 18 have no guardian', QueueWords::title(QueueKey::GuardianMissing, 4));
        $this->assertSame('Payments failed', QueueWords::title(QueueKey::PaymentsToRecover, 0));
        $this->assertSame('Reader or key is offline', QueueWords::title('goneQuiet', 1), 'The text the API sent reads the same.');
    }

    public function test_a_queue_with_no_words_here_reads_as_its_key_in_words(): void
    {
        $this->assertSame('Expired services', QueueWords::title(QueueKey::ExpiredServices, 2));
        $this->assertSame('Later queue', QueueWords::title('laterQueue', 1));
    }
}
