<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where the word "waiver" may still stand, for the standards test's rule `waiverWord`
 * ({@see StandardsChecker}): nothing is named for one agreement (docs/design.md ACC-30). What a place
 * requires is what its areas list, so no field, setting, column, operation, report, permission, refusal, notice,
 * hook, class, file, route, test id or word of a screen is named for a waiver. "Waive" and "waived", the
 * ledger's waiving of an amount, are other words and are not found.
 *
 * It reads the contract, the server's code, routes, configuration, fixtures and tests, the reference
 * frontend's code, routes, views and tests, and the browser tests. The sample set's own document, the
 * liability waiver, keeps its title and its key: its folder of fixtures is not read, and its key,
 * `liabilityWaiver`, and {@see ANYWHERE}'s other name are allowed wherever they are read. Under the tests a
 * test may read that document by its title, so "liability waiver" is allowed there and nowhere else. The
 * migrations, which are never edited once they ran, the documents, the Go programs, vendor and lock files, and
 * the files of {@see RECORD} are not read. A line that, trimmed, begins a comment is passed over: comments are
 * not swept.
 */
final class WaiverWordAllowlist
{
    /** The word, found in any case. */
    public const string WORD = 'waiver';

    /** @var list<string> What may hold the word anywhere it is read: the sample set's own document's names. */
    public const array ANYWHERE = ['/SampleAgreements::WAIVER\b/', '/liabilityWaiver/'];

    /** @var list<string> What may hold the word under the tests alone: the sample set's document by its title. */
    public const array IN_TESTS = ['/liability waiver/i'];

    /** @var list<string> The places read, by their path from the repository's root. */
    public const array READS = [
        'api/openapi.json',
        'server/app/',
        'server/routes/',
        'server/config/',
        'server/database/fixtures/',
        'server/tests/',
        'referenceFrontend/app/',
        'referenceFrontend/routes/',
        'referenceFrontend/resources/',
        'referenceFrontend/tests/',
        'tests/e2e/',
    ];

    /** @var list<string> The places read for tests, where the sample set's document's title is allowed. */
    public const array TESTS = ['server/tests/', 'referenceFrontend/tests/', 'tests/e2e/'];

    /** @var list<string> The folders not read inside those places: the sample set's own fixtures. */
    public const array APART = ['server/database/fixtures/Samples/'];

    /**
     * @var list<string> The files that name the word on purpose, by their path from the repository's root:
     *                   the rule's own, the checker that names it, and the test that an old name sent is refused.
     */
    public const array RECORD = [
        'server/tests/Support/Standards/StandardsChecker.php',
        'server/tests/Support/Standards/WaiverWordAllowlist.php',
        'server/tests/Unit/WaiverWordRuleTest.php',
        'server/tests/Feature/Registrations/RemovedFieldsTest.php',
    ];

    /** The beginnings of a line that is a comment. */
    private const array COMMENT = ['//', '#', '/*', '*', '{{--', '<!--'];

    /**
     * Whether a file is read for the word at all.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        if (in_array($relative, self::RECORD, true) || str_ends_with($relative, '.lock') || str_ends_with($relative, '-lock.json') || str_ends_with($relative, '.md')) {
            return false;
        }
        foreach (self::APART as $folder) {
            if (str_starts_with($relative, $folder)) {
                return false;
            }
        }
        foreach (self::READS as $place) {
            if (str_starts_with($relative, $place) && ! str_contains($relative, '/vendor/') && ! str_contains($relative, '/node_modules/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a line of a file holds the word where nothing above allows it.
     *
     * @param  string  $line  The line's text.
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function holdsTheOldWord(string $line, string $relative): bool
    {
        if (stripos($line, self::WORD) === false) {
            return false;
        }
        $trimmed = ltrim($line);
        foreach (self::COMMENT as $opening) {
            if (str_starts_with($trimmed, $opening)) {
                return false;
            }
        }
        $allowed = self::ANYWHERE;
        foreach (self::TESTS as $place) {
            if (str_starts_with($relative, $place)) {
                $allowed = [...$allowed, ...self::IN_TESTS];
            }
        }

        return stripos((string) preg_replace($allowed, '', $line), self::WORD) !== false;
    }
}
