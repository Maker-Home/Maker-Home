<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\OperatorDetails;
use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\FixedOperatorDetails;
use Tests\Support\SampleOneOffCommand;
use Tests\TestCase;

/**
 * The base of a one-off script: a dry run unless told, the person it is for, and what is asked on a terminal
 * and refused off one.
 */
final class OneOffCommandTest extends TestCase
{
    private const string PERSON = 'h4Tq9ZsL';

    private SampleOneOffCommand $script;

    public function test_a_script_given_its_parameters_still_only_says_what_it_would_change(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run: nothing was written', $printed);
        $this->assertStringContainsString('old', $printed);
        $this->assertTrue($this->onlyRun()->dryRun);
        $this->assertFalse($this->script->runs[0]['wrote']);
    }

    public function test_a_write_without_the_person_it_is_for_is_refused_off_a_terminal(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('A write names the person it is made for', $printed);
        $this->assertSame([], $this->script->runs);
    }

    public function test_a_write_for_a_person_writes_off_a_terminal(): void
    {
        [$exit] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => '0', '--for' => self::PERSON]);

        $this->assertSame(0, $exit);
        $this->assertFalse($this->onlyRun()->dryRun);
        $this->assertSame(self::PERSON, $this->onlyRun()->forPerson?->value);
        $this->assertTrue($this->script->runs[0]['wrote']);
    }

    public function test_on_a_terminal_the_missing_person_and_the_confirmation_are_asked_for(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no'], self::PERSON."\nyes\n");

        $this->assertSame(0, $exit, $printed);
        $this->assertStringContainsString('Who is this change made for?', $printed);
        $this->assertStringContainsString('Write these 1 changes?', $printed);
        $this->assertSame(self::PERSON, $this->onlyRun()->forPerson?->value);
        $this->assertTrue($this->script->runs[0]['wrote']);
    }

    public function test_on_a_terminal_an_empty_answer_for_the_person_writes_nothing(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no'], "\nyes\n");

        $this->assertSame(1, $exit, $printed);
        $this->assertStringContainsString('A write names the person it is made for: give --for=<person id>. Nothing was done.', $printed);
        $this->assertSame([], $this->script->runs);
    }

    public function test_a_write_run_that_names_nobody_cannot_be_made(): void
    {
        $this->expectException(\LogicException::class);
        new OneOffRun(false, null);
    }

    public function test_on_a_terminal_not_confirming_writes_nothing(): void
    {
        [$exit] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no', '--for' => self::PERSON], "no\n");

        $this->assertSame(0, $exit);
        $this->assertFalse($this->script->runs[0]['wrote']);
    }

    public function test_a_missing_argument_is_asked_for_on_a_terminal(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', [], "asked\n");

        $this->assertSame(0, $exit, $printed);
        $this->assertStringContainsString('asked', $printed);
        $this->assertTrue($this->onlyRun()->dryRun);
    }

    public function test_a_missing_argument_is_refused_off_a_terminal(): void
    {
        [$exit] = $this->runCommand('mh:oneoff:sample-rename');

        $this->assertSame(1, $exit);
        $this->assertSame([], $this->script->runs);
    }

    public function test_a_dry_run_value_that_is_neither_yes_nor_no_is_refused_not_guessed(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'maybe']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('neither', $printed);
        $this->assertSame([], $this->script->runs);
    }

    public function test_a_person_id_that_is_not_one_is_refused(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no', '--for' => 'someone']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--for:', $printed);
    }

    public function test_a_person_who_is_not_on_file_is_refused_before_the_script_runs(): void
    {
        [$exit, $printed] = $this->runCommand('mh:oneoff:sample-rename', ['label' => 'new', '--dry-run' => 'no', '--for' => 'P3rs002b']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--for: no person on file has the id P3rs002b', $printed);
        $this->assertSame([], $this->script->runs);
    }

    public function test_a_one_off_script_is_named_under_oneoff(): void
    {
        $this->expectException(\LogicException::class);

        new #[Signature('mh:rename')] class extends OneOffCommand
        {
            /**
             * Nothing.
             *
             * @param  OneOffRun  $run  The run.
             */
            #[\Override]
            protected function perform(OneOffRun $run): int
            {
                return self::SUCCESS;
            }
        };
    }

    /**
     * Register the sample script with this test's application, run from a terminal the test names, so
     * that a write's actor does not hang on where the suite itself runs.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->swap(OperatorDetails::class, new FixedOperatorDetails('test-host', 'operator'));
        // The one person on file, so a run for anyone else is refused before the script runs.
        $people = $this->createStub(PersonRepository::class);
        $people->method('find')->willReturnCallback(static fn (string $publicId): ?Person => $publicId === self::PERSON ? new Person : null);
        $this->swap(PersonRepository::class, $people);

        $this->script = new SampleOneOffCommand;
        $this->app->make(Kernel::class)->registerCommand($this->script);
    }

    /**
     * The one run the script was asked for.
     */
    private function onlyRun(): OneOffRun
    {
        $this->assertCount(1, $this->script->runs);

        return $this->script->runs[0]['run'];
    }
}
