<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * The rule of a contract method's name (docs/codingStandards.md, Naming and words): a public method of a PHP
 * interface under `server/app/Contracts/` is a verb phrase, so it never begins with a preposition or a bare
 * participle. A contributor who knows Laravel's contracts, Flysystem or Omnipay reads `getGuardians` or
 * `list` without a glossary, and reads `of`, `byKeys` or `held` only with one.
 */
final class ContractMethodNames
{
    /** The folder the rule reads, from the repository's root. */
    public const string HOME = 'server/app/Contracts/';

    /** The words a contract method never begins with: the prepositions and the bare participles. */
    public const array FIRST_WORDS = ['of', 'by', 'for', 'in', 'at', 'among', 'between', 'held', 'offered', 'given', 'asked'];

    /**
     * Whether the rule reads a file.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        return str_starts_with($relative, self::HOME);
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
