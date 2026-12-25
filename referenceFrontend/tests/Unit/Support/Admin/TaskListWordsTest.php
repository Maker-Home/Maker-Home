<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\Reference;
use App\ApiClient\TaskFirstTerm;
use App\ApiClient\TaskListKey;
use App\Support\Admin\TaskListWords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers;

/**
 * A task list's words for one item and for several, its key in words where it has none here, and the plan, day and
 * program a member without access yet is named with (QUE-3).
 */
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

    public function test_a_member_without_access_yet_names_the_plan_the_day_the_term_started_and_the_program_not_completed(): void
    {
        $started = (new \DateTimeImmutable('today'))->modify('-3 days');
        $firstTerm = new TaskFirstTerm(ContractAnswers::id('membership'), new Reference(ContractAnswers::id('plan'), '"r2b481bba2b6995cd7f8edb4ec6e6ae19"', 'Sample plan'), new Reference(ContractAnswers::id('program'), '"r350b2c0d4deeb08ae6ca12a5fc98299c"', 'Sample orientation'), $started->format('Y-m-d'));

        $this->assertSame('Sample plan. Term started '.$started->format('j M Y').'; Sample orientation not completed', TaskListWords::firstTerm($firstTerm));
        $this->assertSame('Members without access yet', TaskListWords::title(TaskListKey::MembersWithoutAccessYet, 2));
    }
}
