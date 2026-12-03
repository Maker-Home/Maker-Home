<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The standards test's rule `reauthenticationWord` (Tests\Support\Standards\ReauthenticationWordAllowlist):
 * a line that holds the old word for a reauthentication is found in code, a view and a browser test, a
 * plugin's proof of a call and a test's made-up id are not, and the plugins, the migrations and the files
 * that name the old word on purpose are not read. The samples are text in strings, never files of the
 * repository.
 */
final class ReauthenticationWordRuleTest extends TestCase
{
    public function test_a_planted_use_of_the_old_word_is_found_in_code_in_a_view_and_in_a_browser_test(): void
    {
        $this->assertSame(['reauthenticationWord'], $this->rules('final class FreshProofService', 'server/app/Services/Sample.php'));
        $this->assertSame(['reauthenticationWord'], $this->rules('<p data-testid="proof-action">', 'referenceFrontend/resources/views/admin/sample.blade.php'));
        $this->assertSame(['reauthenticationWord'], $this->rules("    await page.getByTestId('proofGiven').click();", 'tests/e2e/admin/sample.spec.js'));
        $this->assertSame(['reauthenticationWord'], $this->rules('     * The operation asks a recent proof.', 'server/tests/Feature/Sample.php'));
        $this->assertSame(['reauthenticationWord'], $this->rules('     * The proof of who you are is asked again.', 'server/app/Services/SignIn/Sample.php'));
        $this->assertSame([], $this->rules('     * The proof of a type is recorded on the person.', 'server/app/Services/People/Sample.php'));
    }

    public function test_a_calls_proof_and_a_made_up_id_are_allowed_and_beside_a_bare_one_it_is_still_found(): void
    {
        $this->assertSame([], $this->rules('use App\Contracts\Capabilities\CallProof;', 'server/app/Services/Sample.php'));
        $this->assertSame([], $this->rules("    private const string ID = 'ProofProofProofProof01';", 'server/tests/Feature/Sample.php'));
        $this->assertSame(['reauthenticationWord'], $this->rules('    $proof = CallProof::refused($reason);', 'server/app/Services/Sample.php'));
    }

    public function test_the_plugins_migrations_documents_the_reader_and_the_record_are_not_read(): void
    {
        foreach ([
            'server/plugins/Sample/SampleReceiver.php',
            'server/app/Contracts/Capabilities/Sample.php',
            'server/database/migrations/2026_01_01_000000_create_things_table.php',
            'server/README.md',
            'referenceReader/internal/sample.go',
            'server/app/Services/IncomingWebhooks/IncomingWebhookDoor.php',
        ] as $relative) {
            $this->assertSame([], $this->rules('$proof = $receiver->prove($call);', $relative), $relative);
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
