<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\BackupFailure;
use App\Support\Backups\DatabaseAddress;
use App\Support\Backups\PostgresTools;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL's tools (docs/design.md OPS-3, LOG-3, SEC-4), driven with small scripts standing for them:
 * a tool is found in the first folder that has it as a program and refused plainly when none has; its
 * output is handed on and its input fed as they come; the password reaches it in its environment and
 * never on its command line; a failure says the tool's first error line and none of the lines after it,
 * which can quote the data; an output taker that fails ends the tool; and a tool that stops reading its
 * input ends the run with its own words.
 */
final class PostgresToolsTest extends TestCase
{
    /** The password the scripts are given, which must never be on a command line. */
    private const string PASSWORD = 'passwordOfTheAccount';

    public function test_a_tool_is_found_in_the_first_folder_that_holds_it_as_a_program(): void
    {
        $empty = $this->folder();
        $notProgram = $this->folder();
        file_put_contents($notProgram.'/pg_dump', '');
        $holder = $this->folder();
        file_put_contents($holder.'/pg_dump', "#!/bin/sh\n");
        chmod($holder.'/pg_dump', 0o700);

        $this->assertSame($holder.'/pg_dump', (new PostgresTools([$empty, $notProgram, $holder]))->find('pg_dump'));
    }

    public function test_a_missing_tool_is_refused_by_name(): void
    {
        $found = (new PostgresTools([$this->folder()]))->find('pg_restore');

        $this->assertInstanceOf(Refusal::class, $found);
        $this->assertSame([RefusalCode::Unavailable, 'pg_restore is not installed here, so no backup can be created or restored.'], [$found->code, $found->message]);
    }

    public function test_a_dump_hands_on_the_output_and_a_restore_is_fed_its_input(): void
    {
        $dump = $this->script('printf "first piece"; printf " and the rest"');
        $restore = $this->script('cat > "$0.input"');
        $tools = new PostgresTools([]);
        $given = ['one ', str_repeat('x', 200000), ' two'];

        $output = '';
        $tools->dump($dump, $this->address(), 'snapshot-1', static function (string $bytes) use (&$output): void {
            $output .= $bytes;
        });
        $tools->restore($restore, $this->address(), static function () use (&$given): ?string {
            return array_shift($given);
        });

        $this->assertSame('first piece and the rest', $output);
        $this->assertSame('one '.str_repeat('x', 200000).' two', file_get_contents($restore.'.input'));
    }

    public function test_the_password_is_in_the_environment_alone_and_a_failure_says_only_the_first_error_line(): void
    {
        $dump = $this->script(<<<'SCRIPT'
            printf '%s\n' "$@" > "$0.arguments"
            env > "$0.environment"
            printf '\npg_dump: error: query failed: ERROR:  duplicate key value violates unique constraint "people_email"\nDETAIL:  Key (email)=(someone@example.org) already exists.\nCONTEXT:  COPY people, line 5\nCommand was: COPY people FROM stdin;\n' >&2
            exit 1
            SCRIPT);

        try {
            (new PostgresTools([]))->dump($dump, $this->address(), 'snapshot-2', static function (string $bytes): void {});
            $this->fail('The tool failed, and the dump did not say so.');
        } catch (BackupFailure $failure) {
            $this->assertSame('pg_dump ended with exit code 1: pg_dump: error: query failed: ERROR:  duplicate key value violates unique constraint "people_email"', $failure->getMessage());
        }
        $arguments = (string) file_get_contents($dump.'.arguments');
        $this->assertStringContainsString('--snapshot=snapshot-2', $arguments);
        $this->assertStringContainsString('--username=accountName', $arguments);
        $this->assertStringNotContainsString(self::PASSWORD, $arguments);
        $this->assertStringContainsString('PGPASSWORD='.self::PASSWORD, (string) file_get_contents($dump.'.environment'));
    }

    public function test_an_output_taker_that_fails_ends_the_tool_and_its_failure_is_what_is_thrown(): void
    {
        $dump = $this->script('printf "a piece"; exec sleep 60');
        $started = hrtime(true);

        try {
            (new PostgresTools([]))->dump($dump, $this->address(), 'snapshot-3', static function (string $bytes): void {
                throw new \RuntimeException('The writer is full.');
            });
            $this->fail('The taker failed, and the dump did not stop.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('The writer is full.', $failure->getMessage());
        }

        $this->assertLessThan(20, (hrtime(true) - $started) / 1e9, 'The tool was ended, not waited for.');
    }

    public function test_a_tool_that_stops_reading_its_input_ends_the_restore_with_its_own_words(): void
    {
        $restore = $this->script(<<<'SCRIPT'
            exec 0<&-
            echo 'pg_restore: error: input file is too short' >&2
            exit 1
            SCRIPT);
        $pieces = 0;

        try {
            (new PostgresTools([]))->restore($restore, $this->address(), static function () use (&$pieces): ?string {
                $pieces++;

                return $pieces > 200 ? null : str_repeat('y', 65536);
            });
            $this->fail('The tool failed, and the restore did not say so.');
        } catch (BackupFailure $failure) {
            $this->assertSame('pg_restore ended with exit code 1: pg_restore: error: input file is too short', $failure->getMessage());
        }
    }

    /**
     * A script standing for a tool, made a program, in a folder of the run's own.
     *
     * @param  string  $body  What it runs, in the shell.
     */
    private function script(string $body): string
    {
        $path = $this->folder().'/tool';
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0o700);

        return $path;
    }

    /**
     * A database the scripts are pointed at.
     */
    private function address(): DatabaseAddress
    {
        return new DatabaseAddress('databaseHost', '5432', 'accountName', self::PASSWORD, 'databaseName');
    }

    /**
     * A new folder of the run's own.
     */
    private function folder(): string
    {
        $folder = sys_get_temp_dir().'/tools-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700);

        return $folder;
    }
}
