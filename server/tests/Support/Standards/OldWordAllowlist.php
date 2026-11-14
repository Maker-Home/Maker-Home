<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where the letters "provider" may still stand, for the standards test's rule `oldWord`
 * ({@see StandardsChecker}): the installable folder that connects an outside system is a plugin, and the
 * word "provider" alone is no word of this project (docs/design.md section 4). What keeps it is the
 * framework's and the libraries' own: Laravel's service providers and user provider, the sign-on
 * library's column, and classes the framework and the libraries name so.
 *
 * Each pattern is tried on the text of a line, never on its path, and what it matches is taken out of the
 * line before the word is looked for, so a line that holds an allowed use and a bare one beside it is
 * still found. The migration that renamed the old names, its test, this file and the test of the rule
 * name the old word on purpose and are not read; nor are the migrations, which are never edited once they
 * ran, lock files, and the documents, which are held to the word by their own reading.
 */
final class OldWordAllowlist
{
    /** The old word, found in any case. */
    public const string WORD = 'provider';

    /** @var list<string> What may hold the letters anywhere: the framework's and the libraries' names. */
    public const array ANYWHERE = [
        '/[A-Za-z]*ServiceProvider[A-Za-z]*/',
        '/[Ss]ervice[ _]?[Pp]roviders?/',
        '/App\\\\+Providers/',
        '#app/Providers#',
        "/app_path\\('Providers/",
        '#bootstrap/providers\.php#',
        '/\b(?:defaultProviders|getLoadedProviders|getProviderName)\b/',
        '/[Uu]ser providers?/',
        '/\b(?:UserProvider|SignInSessionProvider|DataProvider|LockProvider|TwoFactorAuthenticationProvider)\b/',
        '/[A-Za-z]*FailedJobProvider[A-Za-z]*/',
        "/->provider\\('signInSessions'/",
    ];

    /** @var array<string, list<string>> What may hold the letters in one file only, by its path from the repository's root. */
    public const array IN_FILE = [
        'server/config/app.php' => ["/'providers' =>/"],
        'referenceFrontend/config/app.php' => ["/'providers' =>/"],
        // Laravel's sign-in guards and their user provider are configured here, in the framework's own keys.
        'server/config/auth.php' => ['/[Pp]roviders?/'],
        // The name of the user provider both guards read.
        'server/app/Models/SignIn/SignInSession.php' => ['/\bPROVIDER\b/'],
        // The sign-on library's own column of its clients' table.
        'server/app/Models/SignIn/Client.php' => ['/\bprovider\b/'],
        'server/app/Services/SignIn/ClientService.php' => ['/\bprovider\b/'],
    ];

    /** @var list<string> The files that name the old word on purpose, by their path from the repository's root. */
    public const array RECORD = [
        'server/database/migrations/2026_11_14_400000_rename_providers_to_plugins.php',
        'server/tests/Feature/Integrations/RenameToPluginsMigrationTest.php',
        'server/tests/Support/Standards/OldWordAllowlist.php',
        'server/tests/Unit/OldWordRuleTest.php',
    ];

    /**
     * Whether a file is read for the old word at all: not a migration, a lock file, a document or one of
     * {@see RECORD}.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        return ! in_array($relative, self::RECORD, true)
            && ! str_contains($relative, '/database/migrations/')
            && ! str_ends_with($relative, '.lock') && ! str_ends_with($relative, '-lock.json')
            && ! str_ends_with($relative, '.md');
    }

    /**
     * Whether a line of a file holds the old word where nothing above allows it.
     *
     * @param  string  $line  The line's text.
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function holdsTheOldWord(string $line, string $relative): bool
    {
        if (stripos($line, self::WORD) === false) {
            return false;
        }
        $left = (string) preg_replace([...self::ANYWHERE, ...(self::IN_FILE[$relative] ?? [])], '', $line);

        return stripos($left, self::WORD) !== false;
    }
}
