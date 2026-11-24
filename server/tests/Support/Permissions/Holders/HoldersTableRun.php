<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

/**
 * Runs the table of holders by its path, outside every suite: `./mh test phpunit
 * tests/Support/Permissions/Holders/HoldersTableRun.php --no-coverage --filter test_write_the_table` writes
 * `holders.tsv` and `holderPairs.tsv` from the code it runs on, and `--filter
 * test_the_code_answers_as_the_table_says` asks the code again and fails every cell that differs.
 */
final class HoldersTableRun extends HoldersTable
{
    public function test_write_the_table(): void
    {
        $this->writeTable();
    }

    public function test_the_code_answers_as_the_table_says(): void
    {
        $this->compareTable();
    }
}
