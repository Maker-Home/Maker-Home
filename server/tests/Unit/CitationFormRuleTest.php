<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `citationForm` (Tests\Support\Standards\StandardsChecker): a path to a design
 * document or a workflows document under `docs/` is found on any line, with or without backticks around it,
 * before an id, before a section or alone. The samples are text in strings, never files of the repository.
 */
final class CitationFormRuleTest extends TestCase
{
    public function test_the_path_before_an_id_is_found(): void
    {
        $this->assertSame(['citationForm'], $this->rules("<?php\n// The reader asks once a minute (docs/design.md ACC-8, D266).\n", 'server/public/sample.php'));
        $this->assertSame(['citationForm'], $this->rules("// The display shows the next session (docs/design.md HW-14).\n", 'referenceWallDisplay/sample.go'));
        $this->assertSame(['citationForm'], $this->rules("The install ends with the first system admin signed in (docs/workflows.md W-113).\n", 'production/sample.md'));
    }

    public function test_the_path_in_backticks_before_an_id_is_found(): void
    {
        $this->assertSame(['citationForm'], $this->rules("A key is shown once (`docs/design.md` HW-4).\n", 'production/sample.md'));
    }

    public function test_the_path_before_a_section_is_found(): void
    {
        $this->assertSame(['citationForm'], $this->rules("<?php\n// The vocabulary is docs/design.md section 4.\n", 'server/public/sample.php'));
    }

    public function test_the_path_alone_is_found(): void
    {
        $this->assertSame(['citationForm'], $this->rules("<?php\n// The specification is docs/design.md, read before any change.\n", 'server/public/sample.php'));
    }

    public function test_a_bare_id_passes(): void
    {
        $this->assertSame([], $this->rules("<?php\n// The reader asks once a minute (ACC-8); docs/README.md says which file holds it.\n", 'server/public/sample.php'));
    }

    /**
     * The rules a text breaks, of this rule's own type and every other.
     *
     * @param  string  $text  The text.
     * @param  string  $relative  The path it is read as, from the repository's root.
     * @return list<string>
     */
    private function rules(string $text, string $relative): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, (new StandardsChecker('/nowhere'))->checkText($text, $relative));
    }
}
