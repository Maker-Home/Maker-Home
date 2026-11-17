<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where the word "proof" may still stand, for the standards test's rule `reauthenticationWord`
 * ({@see StandardsChecker}): a person proving again who they are is a reauthentication, in the code, the
 * database, the contract and the screens (docs/design.md section 4). What keeps the word is a proof of
 * something else: a proof of address, which is a type of identity document, a plugin's proof of where an
 * incoming call came from, with the core's code and tests that handle one, a second factor's proof in a
 * token, the proofs of concept, a write that outlasts a rollback, and the made-up ids of tests that
 * merely spell it. The migration that renamed the old names
 * and its test name them on purpose.
 *
 * Each pattern is tried on the text of a line, and what it matches is taken out of the line before the
 * word is looked for. A license's own text, the libraries copied in whole, the migrations, lock files,
 * the documents, the reader, the plugins and their interfaces, and the files of {@see RECORD} are not
 * read.
 */
final class ReauthenticationWordAllowlist
{
    /** The old word, found in any case. */
    public const string WORD = 'proof';

    /** @var list<string> What may hold the word anywhere. */
    public const array ANYWHERE = [
        '/CallProofVerdict|CallProof|SignedNoticeProof|NoticeProof|EventProof|NotificationProof/',
        '/factorProof|FactorProof|proofOfConceptsToTestFirst|proofs? of concepts?|the_proofs_included|RollbackProofWrites/i',
        // Made-up ids, secrets and passwords of tests.
        '/ProofProofProofProof01|Proof00000000000000000\d\d?|ProofLink000000000000001|ProofId000000000000001|AnotherProofEntirely01/',
        '/FreshProofRequestId001|PasswordProofPassword1|theSecretOfAProofsLinkNeverKeptAnywhere0|aSecretOfTheProofsLinkNobodyKeeps01234567/',
        "/'Proof01'|'proof1'|'proofOne'/",
        // What an outside system sends is its own proof, which its plugin reads.
        "/own proof, which (its|the) plugin's code reads|outside system's own proof|plugin's own proof|^\s*\* proof, for the plugin's code/",
        '/the proof that the mechanism/',
        // A proof of address is a type of identity document, looked at in an identity check.
        '/proofOfAddress|ProofOfAddress|proof of (a local |their |the person\'s )?address/i',
    ];

    /** @var list<string> The files that hold the word on purpose, by their path from the repository's root. */
    public const array RECORD = [
        'server/app/Services/IncomingWebhooks/IncomingWebhookDoor.php',
        'server/app/Services/IncomingWebhooks/IncomingWebhookRows.php',
        'server/app/Services/IncomingWebhooks/IncomingWebhookWorker.php',
        'server/app/Services/Integrations/GuardedWebhookReceiver.php',
        'server/tests/Feature/IncomingWebhooks/GuardedWebhookReceiverTest.php',
        'server/tests/Feature/Notifications/PluginsThroughRegistryTest.php',
        'server/tests/Support/Integrations/Conformance/TextReplyCases.php',
        'server/tests/Support/Integrations/Conformance/WebhookReceiverConformance.php',
        'server/tests/Support/Integrations/Conformance/Broken/BrokenReceiverSuite.php',
        'server/tests/Unit/Integrations/ContractValuesTest.php',
        'server/tests/Unit/Integrations/WebhookReceiverConformanceFailsBrokenReceiversTest.php',
        'server/tests/Feature/Database/RenameToReauthenticationMigrationTest.php',
        'server/tests/Support/Standards/ReauthenticationWordAllowlist.php',
        'server/tests/Unit/ReauthenticationWordRuleTest.php',
    ];

    /** @var list<string> The folders not read, by their path from the repository's root. */
    public const array APART = ['referenceReader/', 'server/plugins/', 'server/app/Contracts/Capabilities/', 'proofOfConceptsToTestFirst/'];

    /**
     * Whether a file is read for the old word at all.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        foreach (self::APART as $folder) {
            if (str_starts_with($relative, $folder)) {
                return false;
            }
        }

        return ! in_array($relative, self::RECORD, true)
            && ! str_contains($relative, '/database/migrations/')
            && ! str_ends_with($relative, '.lock') && ! str_ends_with($relative, '-lock.json')
            && ! str_ends_with($relative, '.md')
            && ! str_starts_with(basename($relative), 'LICENSE') && ! str_contains($relative, '/public/assets/vendor/');
    }

    /**
     * Whether a line of a file holds the old word where nothing above allows it.
     *
     * @param  string  $line  The line's text.
     */
    public static function holdsTheOldWord(string $line): bool
    {
        if (stripos($line, self::WORD) === false) {
            return false;
        }

        return stripos((string) preg_replace(self::ANYWHERE, '', $line), self::WORD) !== false;
    }
}
