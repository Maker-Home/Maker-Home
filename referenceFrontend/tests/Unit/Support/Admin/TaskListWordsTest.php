<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\TaskListKey;
use App\Support\Admin\TaskListWords;
use PHPUnit\Framework\TestCase;

final class TaskListWordsTest extends TestCase
{
    public function test_a_task_list_reads_its_words_for_one_item_and_for_several(): void
    {
        $this->assertSame('Member under 18 has no guardian', TaskListWords::title(TaskListKey::GuardianMissing, 1));
        $this->assertSame('Members under 18 have no guardian', TaskListWords::title(TaskListKey::GuardianMissing, 4));
        $this->assertSame('Payments failed', TaskListWords::title(TaskListKey::PaymentsToRecover, 0));
        $this->assertSame('Reader or key is offline', TaskListWords::title('goneQuiet', 1), 'The text the API sent reads the same.');
    }

    public function test_a_task_list_with_no_words_here_reads_as_its_key_in_words(): void
    {
        $this->assertSame('Expired items', TaskListWords::title(TaskListKey::ExpiredItems, 2));
        $this->assertSame('Later list', TaskListWords::title('laterList', 1));
    }
}
