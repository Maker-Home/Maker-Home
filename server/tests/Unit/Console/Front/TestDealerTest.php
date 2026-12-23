<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\FeatureRuns;
use App\Console\Front\TestDealer;
use App\Console\Front\TestTimings;
use PHPUnit\Framework\TestCase;

/**
 * How the test classes are dealt out to runs: by their last times, by their number of tests where there is no
 * record, and a slow class by its tests.
 */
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

    public function test_a_slow_class_is_dealt_by_its_tests_unless_one_depends_on_another_and_a_run_names_its_tests_by_filter(): void
    {
        $class = "#[Group('slow')]\nfinal class %s\n{\n    %s\n    public function test_one(): void {}\n\n    public function test_two(): void {}\n\n    public function test_three(): void {}\n}\n";
        $sources = [
            'tests/Feature/WalkTest.php' => sprintf($class, 'WalkTest', ''),
            'tests/Feature/ChainTest.php' => sprintf($class, 'ChainTest', "#[Depends('test_one')]"),
            'tests/Feature/QuickTest.php' => str_replace("#[Group('slow')]\n", '', sprintf($class, 'QuickTest', '')),
        ];
        $tests = [];
        foreach (array_keys($sources) as $file) {
            $name = 'Tests\\Feature\\'.basename($file, '.php');
            $tests[$file] = [$name.'::test_one', $name.'::test_two', $name.'::test_three'];
        }
        $apart = array_filter(array_map(TestDealer::testsRunAlone(...), $sources));
        $record = TestTimings::fromJunit($this->junit([
            'Tests\Feature\WalkTest' => ['test_one' => 90.0, 'test_two' => 80.0, 'test_three' => 70.0],
            'Tests\Feature\ChainTest' => ['test_one' => 10.0, 'test_two' => 10.0, 'test_three' => 10.0],
            'Tests\Feature\QuickTest' => ['test_one' => 1.0, 'test_two' => 1.0, 'test_three' => 1.0],
        ]));

        $runs = TestDealer::deal($tests, $record, 4, $apart);

        // The slow class is three units of 90, 80 and 70; the one whose tests depend on each other is one of 30,
        // and the class that is not slow is one of 3.
        $this->assertSame(['tests/Feature/WalkTest.php' => ['test_one', 'test_two', 'test_three']], $apart);
        $this->assertSame([
            ['tests/Feature/WalkTest.php::test_one'],
            ['tests/Feature/WalkTest.php::test_two'],
            ['tests/Feature/WalkTest.php::test_three'],
            ['tests/Feature/ChainTest.php', 'tests/Feature/QuickTest.php'],
        ], $runs);
        $this->assertSame(['--filter', '/^(?:Tests\\\\Feature\\\\WalkTest\\:\\:test_one\\b)/'], FeatureRuns::filterOf($runs[0]));
        $this->assertSame([], FeatureRuns::filterOf($runs[3]));
        $mixed = FeatureRuns::filterOf(['tests/Feature/ChainTest.php', 'tests/Feature/WalkTest.php::test_two'])[1];
        $this->assertSame(1, preg_match($mixed, 'Tests\Feature\ChainTest::test_three'));
        $this->assertSame(1, preg_match($mixed, 'Tests\Feature\WalkTest::test_two with data set #0'));
        $this->assertSame(0, preg_match($mixed, 'Tests\Feature\WalkTest::test_one'));
    }

    public function test_a_class_with_one_slow_method_is_not_slow_and_is_dealt_as_one_unit(): void
    {
        $source = "<?php\n\nfinal class MarkedTest\n{\n    #[Group('slow')]\n    public function test_one(): void {}\n\n    public function test_two(): void {}\n}\n";
        $tests = ['tests/Feature/MarkedTest.php' => ['Tests\Feature\MarkedTest::test_one', 'Tests\Feature\MarkedTest::test_two']];

        $runs = TestDealer::deal($tests, TestTimings::none(), 4, array_filter(['tests/Feature/MarkedTest.php' => TestDealer::testsRunAlone($source)]));

        $this->assertFalse(TestDealer::isSlow($source));
        $this->assertTrue(TestDealer::isSlow("<?php\n\n#[Group('slow')]\nfinal class WalkTest\n{\n}\n"));
        $this->assertSame([['tests/Feature/MarkedTest.php']], $runs);
    }

    public function test_the_slices_hold_every_test_once_are_the_same_each_time_and_are_dealt_by_their_number_of_tests_alone(): void
    {
        $record = TestTimings::fromJunit($this->junit([
            'Tests\Feature\SlowTest' => ['test_one' => 40.0, 'test_two' => 20.0],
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

        $slices = [TestDealer::shard($tests, 1, 2), TestDealer::shard($tests, 2, 2)];

        // By the number of tests, never by the record: two tests and one against two and one, as the runs
        // are dealt without a record.
        $this->assertSame(TestDealer::deal($tests, TestTimings::none(), 2), array_map(static function (array $slice): array {
            $files = array_keys($slice);
            sort($files);

            return $files;
        }, $slices));
        $this->assertNotSame(TestDealer::deal($tests, $record, 2), array_map(static fn (array $slice): array => array_keys($slice), $slices));
        $this->assertSame($slices, [TestDealer::shard($tests, 1, 2), TestDealer::shard($tests, 2, 2)]);
        $three = [];
        foreach ([1, 2, 3] as $number) {
            foreach (TestDealer::shard($tests, $number, 3) as $methods) {
                array_push($three, ...$methods);
            }
        }
        $this->assertEqualsCanonicalizing(array_merge(...array_values($tests)), $three);
        $this->assertSame([], TestDealer::shard($tests, 5, 5), 'A slice past the units holds nothing.');
    }

    public function test_a_test_dealt_apart_stays_apart_in_its_slice(): void
    {
        $tests = [
            'tests/Feature/WalkTest.php' => ['Tests\Feature\WalkTest::test_one', 'Tests\Feature\WalkTest::test_two', 'Tests\Feature\WalkTest::test_three'],
            'tests/Feature/QuickTest.php' => ['Tests\Feature\QuickTest::test_one'],
        ];
        $apart = ['tests/Feature/WalkTest.php' => ['test_one', 'test_two', 'test_three']];
        $record = TestTimings::fromJunit($this->junit([
            'Tests\Feature\WalkTest' => ['test_one' => 90.0, 'test_two' => 80.0, 'test_three' => 70.0],
            'Tests\Feature\QuickTest' => ['test_one' => 1.0],
        ]));

        $slice = TestDealer::shard($tests, 2, 2, $apart);

        // Four units of one each, by name once the weights tie: the second slice holds two of the class's
        // tests, and its runs deal them apart.
        $this->assertSame(['tests/Feature/WalkTest.php' => ['Tests\Feature\WalkTest::test_one', 'Tests\Feature\WalkTest::test_two']], $slice);
        $this->assertSame([['tests/Feature/WalkTest.php::test_one'], ['tests/Feature/WalkTest.php::test_two']], TestDealer::deal($slice, $record, 2, $apart));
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
