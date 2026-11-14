<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

/**
 * The known vulnerabilities in the dependencies that the project has accepted, each with its reason
 * (docs/design.md SEC-27): the one place an advisory is set aside, so `mh lint dependencies` passes while
 * it is reported. An advisory is named by the id its database gives it on GitHub (`GHSA-...`), which the
 * PHP and the JavaScript advisory databases both carry, or by its CVE. An acceptance is for one package,
 * and no other package's advisory of that id passes.
 *
 * Adding one is a review point, as adding a package is (docs/codingStandards.md, Dependencies): it says
 * why the hazard does not reach this system and what ends the acceptance. One that no longer matches an
 * advisory is reported, to be removed.
 */
final class AcceptedAdvisories
{
    /** @var array<string, array{package: string, reason: string}> The accepted advisories, by id. */
    public const array ACCEPTED = [
        'GHSA-w3p9-g4p2-h3rr' => [
            'package' => 'phpseclib/phpseclib',
            'reason' => 'Laravel Passport requires phpseclib at exactly 4.0.1, and the fix is in 4.0.3. The advisory is about parsing an encrypted key, PFX or CMS with an unbounded key-derivation work factor. The only code that loads phpseclib is Passport\'s own passport:keys command, which the server does not offer (App\Support\SignIn\PassportWithoutCommands): the token signing pair is made with OpenSSL (App\Services\SignIn\SigningKeys) and nothing parses an outside key, PFX or CMS. Removed when Passport allows a fixed version.',
        ],
    ];

    /**
     * Whether an advisory of a package is accepted.
     *
     * @param  string  $package  The package's name, as its manager names it.
     * @param  list<string>  $ids  Every id the advisory carries.
     */
    public static function accepts(string $package, array $ids): bool
    {
        foreach ($ids as $id) {
            if ((self::ACCEPTED[$id]['package'] ?? null) === $package) {
                return true;
            }
        }

        return false;
    }
}
