<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where the letters "kind" may still stand, for the standards test's rule `typeWord`
 * ({@see StandardsChecker}): the word is type, never kind, in the code, the database, the contract and
 * the screens (`docs/reference/glossary.md`). What keeps it is what was written before the rename and is
 * read as it was: the migration that renamed the old names and its test, the trail's fingerprints and
 * the columns the trail had, the column of the deferred steps a fresh install meets before the rename,
 * the two plugins that read what they kept under the old name, the frontend's test of the words a
 * person reads, PostgreSQL's own `relkind`, and the Wild Apricot plugin's reading of the key under which
 * the account's answer gives the type of a level's renewal period, with the fake account and the test
 * that hold it.
 *
 * Each pattern is tried on the text of a line, and what it matches is taken out of the line before the
 * word is looked for. A license's own text, the libraries copied in whole, the migrations, which are
 * never edited once they ran but for the names of code they call, lock files, the documents, the
 * reader, which keeps its own words, and the files of {@see RECORD} are not read.
 */
final class TypeWordAllowlist
{
    /** The old word, found in any case. */
    public const string WORD = 'kind';

    /** @var list<string> What may hold the letters anywhere. */
    public const array ANYWHERE = ['/\brelkind\b/'];

    /** @var list<string> The files that name the old word on purpose, by their path from the repository's root. */
    public const array RECORD = [
        'server/tests/Feature/Database/RenameKindToTypeMigrationTest.php',
        // It replays an earlier migration on rows written under the names they had then.
        'server/tests/Feature/Integrations/RenameToPluginsMigrationTest.php',
        'server/app/Services/Audit/AuditFingerprinter.php',
        'server/app/Services/Audit/AuditTrailColumns.php',
        'server/tests/Unit/Audit/AuditFingerprinterTest.php',
        'server/app/Services/Database/DeferredStepStore.php',
        'server/plugins/FolderBackup/FolderBackupDestination.php',
        'server/plugins/FolderBackup/Tests/FolderBackupDestinationTest.php',
        'server/plugins/PayPal/PayPalPayments.php',
        'server/plugins/PayPal/Tests/PayPalCheckoutTest.php',
        // The account's answer names the type of a level's renewal period by the old word.
        'server/plugins/WildApricot/WildApricotImportSource.php',
        'server/plugins/WildApricot/Tests/RecordedAccount.php',
        'server/plugins/WildApricot/Tests/WildApricotImportSourceTest.php',
        'server/plugins/WildApricot/Tests/WildApricotPageTest.php',
        'referenceFrontend/tests/Feature/WordsTest.php',
        'server/tests/Support/Standards/TypeWordAllowlist.php',
        'server/tests/Unit/TypeWordRuleTest.php',
    ];

    /** @var list<string> The folders not read, by their path from the repository's root. */
    public const array APART = ['referenceReader/'];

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
     * Whether a line of a file holds the old word where nothing above allows it, as a word or a piece of one, and
     * not as letters that run across a boundary of camel case.
     *
     * @param  string  $line  The line's text.
     */
    public static function holdsTheOldWord(string $line): bool
    {
        if (stripos($line, self::WORD) === false) {
            return false;
        }

        $line = (string) preg_replace(self::ANYWHERE, '', $line);
        preg_match_all('/'.self::WORD.'/i', $line, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$letters]) {
            // Letters that run across a boundary of camel case are two words, as `CheckInDelete` is.
            if (preg_match('/[a-z][A-Z]/', $letters) !== 1) {
                return true;
            }
        }

        return false;
    }
}
