<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `waiverWord` (Tests\Support\Standards\WaiverWordAllowlist): a line that names one
 * agreement as the waiver is found in code, in a view, in the contract and in a browser test; a comment line, a
 * migration, the sample set's own fixtures and the sample's title in a test are not, and the ledger's waiving
 * of an amount is another word. The samples are text in strings, never files of the repository.
 */
final class WaiverWordRuleTest extends TestCase
{
    public function test_a_planted_use_is_found_in_code_in_a_view_in_the_contract_and_in_a_browser_test(): void
    {
        $this->assertSame(['waiverWord'], $this->rules("    public const string WAIVER = 'sessionWaiver';", 'server/app/Support/Sample.php'));
        $this->assertSame(['waiverWord'], $this->rules('<p>Sign the waiver first.</p>', 'referenceFrontend/resources/views/public/sample.blade.php'));
        $this->assertSame(['waiverWord'], $this->rules('        "waiverAsked": {', 'api/openapi.json'));
        $this->assertSame(['waiverWord'], $this->rules("    await page.getByTestId('sessionWaiver').click();", 'tests/e2e/public/sample.spec.js'));
        $this->assertSame(['waiverWord'], $this->rules("        \$this->assertSame(true, \$row['waiverCurrent']);", 'server/tests/Feature/Sample.php'));
    }

    public function test_a_comment_a_migration_the_samples_and_the_sample_s_title_in_a_test_are_not_found(): void
    {
        $this->assertSame([], $this->rules('     * Whether the waiver is asked.', 'server/app/Support/Sample.php'));
        $this->assertSame([], $this->rules('        // The waiver, as it was.', 'server/app/Support/Sample.php'));
        $this->assertSame([], $this->rules("        DB::statement('ALTER TABLE sessions RENAME COLUMN waiver_asked TO agreements_asked');", 'server/database/migrations/2026_01_01_000000_rename_things.php'));
        $this->assertSame([], $this->rules("        'liabilityWaiver' => ['Liability waiver', 'The words.'],", 'server/database/fixtures/Samples/SampleSetWords.php'));
        $this->assertSame([], $this->rules("        \$this->assertSee('Liability waiver');", 'server/tests/Feature/Sample.php'));
        $this->assertSame([], $this->rules('        $document = $samples->agreements[SampleAgreements::WAIVER] ?? $samples->liabilityWaiver();', 'server/database/fixtures/Sample.php'));
        $this->assertSame([], $this->rules("        \$line->waived = 'The fee is waived.';", 'server/app/Services/Sample.php'));
    }

    public function test_the_sample_s_title_is_found_outside_the_tests(): void
    {
        $this->assertSame(['waiverWord'], $this->rules("        'agreement' => 'Liability waiver',", 'server/app/Services/Sample.php'));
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
