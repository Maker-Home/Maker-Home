<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\TestDealer;
use App\Console\Front\TestTimings;
use PHPUnit\Framework\TestCase;

final class TestDealerTest extends TestCase
{
    public function test_classes_are_dealt_out_by_their_last_times_so_the_runs_end_together_and_each_is_in_one_run(): void
    {
        $record = TestTimings::fromJunit($this->junit([
            'Tests\Feature\SlowTest' => ['test_one' => 40.0, 'test_two with data set "a"' => 10.0, 'test_two with data set "b"' => 10.0],
            'Tests\Feature\MiddleTest' => ['test_one' => 30.0],
            'Tests\Feature\QuickTest' => ['test_one' => 20.0],
            'Tests\Feature\TinyTest' => ['test_one' => 5.0, 'test_two' => 5.0],
        ]));
        $tests = [
            'tests/Feature/QuickTest.php' => ['Tests\Feature\QuickTest::test_one'],
            'tests/Feature/SlowTest.php' => ['Tests\Feature\SlowTest::test_one', 'Tests\Feature\SlowTest::test_two'],
            'tests/Feature/MiddleTest.php' => ['Tests\Feature\MiddleTest::test_one'],
            'tests/Feature/TinyTest.php' => ['Tests\Feature\TinyTest::test_one', 'Tests\Feature\TinyTest::test_two'],
        ];

        $runs = TestDealer::deal($tests, $record, 2);

        // 60 seconds alone, against 30 + 20 + 10.
        $this->assertSame([['tests/Feature/SlowTest.php'], ['tests/Feature/MiddleTest.php', 'tests/Feature/QuickTest.php', 'tests/Feature/TinyTest.php']], $runs);
        $this->assertEqualsCanonicalizing(array_keys($tests), array_merge(...$runs));
    }

    public function test_only_the_chosen_tests_weigh_and_one_the_record_lacks_weighs_its_mean(): void
    {
        $record = TestTimings::fromJunit($this->junit([
            'Tests\Feature\ATest' => ['test_slow' => 100.0, 'test_quick' => 2.0],
            'Tests\Feature\BTest' => ['test_one' => 3.0],
        ]));

        // A weighs 2 for the one test chosen of it; C is new and weighs the mean, 35.
        $runs = TestDealer::deal([
            'tests/Feature/ATest.php' => ['Tests\Feature\ATest::test_quick'],
            'tests/Feature/BTest.php' => ['Tests\Feature\BTest::test_one'],
            'tests/Feature/CTest.php' => ['Tests\Feature\CTest::test_new'],
        ], $record, 2);

        $this->assertSame([['tests/Feature/CTest.php'], ['tests/Feature/ATest.php', 'tests/Feature/BTest.php']], $runs);
    }

    public function test_without_a_record_classes_are_dealt_out_by_their_number_of_tests_and_no_run_is_left_empty(): void
    {
        $tests = [
            'tests/Feature/ATest.php' => ['Tests\Feature\ATest::a', 'Tests\Feature\ATest::b', 'Tests\Feature\ATest::c'],
            'tests/Feature/BTest.php' => ['Tests\Feature\BTest::a', 'Tests\Feature\BTest::b'],
            'tests/Feature/CTest.php' => ['Tests\Feature\CTest::a'],
        ];

        $this->assertSame([['tests/Feature/ATest.php'], ['tests/Feature/BTest.php', 'tests/Feature/CTest.php']], TestDealer::deal($tests, TestTimings::none(), 2));
        $this->assertCount(3, TestDealer::deal($tests, TestTimings::none(), 16));
        $this->assertSame([], TestDealer::deal([], TestTimings::none(), 4));
    }

    public function test_a_later_runs_times_are_laid_over_the_record_and_it_is_written_as_a_junit_log(): void
    {
        $record = TestTimings::fromJunit($this->junit(['Tests\Feature\ATest' => ['test_one' => 1.0, 'test_two' => 2.0]]))
            ->merge(TestTimings::fromJunit($this->junit(['Tests\Feature\ATest' => ['test_two' => 5.0], 'Tests\Feature\BTest' => ['test_one' => 3.0]])));

        $kept = TestTimings::fromJunit($record->toJunit());

        $this->assertSame(['Tests\Feature\ATest::test_one' => 1.0, 'Tests\Feature\ATest::test_two' => 5.0, 'Tests\Feature\BTest::test_one' => 3.0], $kept->byMethod());
        $this->assertTrue(TestTimings::fromJunit('not a log')->isEmpty());
    }

    /**
     * A JUnit log as PHPUnit writes one, its suites nested.
     *
     * @param  array<string, array<string, float>>  $classes  Each class to its test cases' times.
     */
    private function junit(array $classes): string
    {
        $suites = '';
        foreach ($classes as $class => $cases) {
            $suites .= '<testsuite name="'.$class.'">';
            foreach ($cases as $name => $time) {
                $suites .= '<testcase name="'.htmlspecialchars($name, ENT_XML1 | ENT_QUOTES).'" class="'.$class.'" classname="'.str_replace('\\', '.', $class).'" file="/srv/x.php" time="'.$time.'"/>';
            }
            $suites .= '</testsuite>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="Feature">'.$suites.'</testsuite></testsuites>';
    }
}
