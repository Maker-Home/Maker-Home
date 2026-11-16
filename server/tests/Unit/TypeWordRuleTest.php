<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `typeWord` (Tests\Support\Standards\TypeWordAllowlist): a line that holds the
 * old word for a type is found in code, a view and a browser test, PostgreSQL's own `relkind` is not, and
 * the files that name the old word on purpose are not read. The samples are text in strings, never files
 * of the repository.
 */
final class TypeWordRuleTest extends TestCase
{
    public function test_a_planted_use_of_the_old_word_is_found_in_code_in_a_view_and_in_a_browser_test(): void
    {
        $this->assertSame(['typeWord'], $this->rules('enum HardwareKind: string', 'server/app/Enums/Sample.php'));
        $this->assertSame(['typeWord'], $this->rules('<legend>What kind of hardware</legend>', 'referenceFrontend/resources/views/admin/sample.blade.php'));
        $this->assertSame(['typeWord'], $this->rules("    await page.getByTestId('hardwareKind').click();", 'tests/e2e/admin/sample.spec.js'));
        $this->assertSame(['typeWord'], $this->rules("        'record_kind' => 'person',", 'server/tests/Feature/Sample.php'));
    }

    public function test_postgresqls_own_word_beside_a_bare_one_is_still_found_and_alone_is_allowed(): void
    {
        $this->assertSame([], $this->rules("SELECT relname FROM pg_class WHERE relkind = 'r'", 'server/tests/Feature/Sample.php'));
        $this->assertSame(['typeWord'], $this->rules("SELECT relname, kind FROM pg_class WHERE relkind = 'r'", 'server/tests/Feature/Sample.php'));
    }

    public function test_migrations_documents_the_reader_and_the_record_are_not_read(): void
    {
        foreach ([
            'server/database/migrations/2026_01_01_000000_create_things_table.php',
            'server/README.md',
            'referenceReader/internal/sample.go',
            'server/app/Services/Audit/AuditFingerprinter.php',
            'referenceFrontend/tests/Feature/WordsTest.php',
        ] as $relative) {
            $this->assertSame([], $this->rules("\$table->text('kind');", $relative), $relative);
        }
    }

    /**
     * The rules a line breaks, of this rule's own type and every other.
     *
     * @param  string  $line  The line.
     * @param  string  $relative  The path it is read as, from the repository's root.
     * @return list<string>
     */
    private function rules(string $line, string $relative): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, (new StandardsChecker('/nowhere'))->checkText($line, $relative));
    }
}
