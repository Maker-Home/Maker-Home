<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * The rule of a contract method's name (docs/codingStandards.md, Naming and words): a public method of a PHP
 * interface under `server/app/Contracts/` is a verb phrase, so it never begins with a preposition or a bare
 * participle. A contributor who knows Laravel's contracts, Flysystem or Omnipay reads `getGuardians` or
 * `list` without a glossary, and reads `of`, `byKeys` or `held` only with one. The contracts are renamed
 * to the rule a part at a time: what is still to be renamed is listed in {@see STILL_TO_SWEEP}, so the rule
 * holds now for what was renamed and fails new drift, and each part leaves the list as it is renamed.
 */
final class ContractMethodNames
{
    /** The folder the rule reads, from the repository's root. */
    public const string HOME = 'server/app/Contracts/';

    /** The words a contract method never begins with: the prepositions and the bare participles. */
    public const array FIRST_WORDS = ['of', 'by', 'for', 'in', 'at', 'among', 'between', 'held', 'offered', 'given', 'asked'];

    /** The folders and files still to be renamed to the rule, from the repository's root; each leaves the list as it is renamed. */
    public const array STILL_TO_SWEEP = [
        'server/app/Contracts/Access/',
        'server/app/Contracts/Agreements/',
        'server/app/Contracts/CallerAddress.php',
        'server/app/Contracts/Capabilities/MessageRepliesOfPlugins.php',
        'server/app/Contracts/Certifications/',
        'server/app/Contracts/EventGround/',
        'server/app/Contracts/Includes/',
        'server/app/Contracts/Items/',
        'server/app/Contracts/Ledger/',
        'server/app/Contracts/Memberships/',
        'server/app/Contracts/NoShows/',
        'server/app/Contracts/Notifications/',
        'server/app/Contracts/Payments/',
        'server/app/Contracts/People/',
        'server/app/Contracts/PeopleSets/',
        'server/app/Contracts/PermissionAnswer.php',
        'server/app/Contracts/Permissions/',
        'server/app/Contracts/Search/',
        'server/app/Contracts/SignIn/',
        'server/app/Contracts/SignInPages/',
    ];

    /**
     * Whether the rule reads a file.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        if (! str_starts_with($relative, self::HOME)) {
            return false;
        }
        foreach (self::STILL_TO_SWEEP as $place) {
            if (str_starts_with($relative, $place)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What is wrong with a contract method's name; null where it keeps the rule.
     *
     * @param  string  $method  The method's name.
     */
    public static function problem(string $method): ?string
    {
        $first = strtolower((string) (preg_split('/(?=[A-Z])/', $method) ?: [''])[0]);

        return in_array($first, self::FIRST_WORDS, true) ? "the contract method {$method} begins with {$first}, not a verb" : null;
    }
}
