<?php

declare(strict_types=1);

namespace Tests\Unit\Backups;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Backups\PostgresTools;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * Finding PostgreSQL's tools (docs/design.md OPS-3): a tool is found in the first folder that has it as
 * a program, and refused plainly when no folder has it.
 */
final class PostgresToolsTest extends TestCase
{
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
        $this->assertSame([RefusalCode::Unavailable, 'pg_restore is not installed here, so no backup can be made or restored.'], [$found->code, $found->message]);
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
