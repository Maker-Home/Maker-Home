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
final readonly class AcceptedAdvisories
{
    /** @var array<string, array{package: string, reason: string}> The accepted advisories, by id. */
    public const array ACCEPTED = [];

    /**
     * The acceptances the check judges by: the list above, unless a test gives its own.
     *
     * @param  array<string, array{package: string, reason: string}>  $accepted  The accepted advisories, by id.
     */
    public function __construct(public array $accepted = self::ACCEPTED) {}

    /**
     * Whether an advisory of a package is accepted.
     *
     * @param  string  $package  The package's name, as its manager names it.
     * @param  list<string>  $ids  Every id the advisory carries.
     */
    public function accepts(string $package, array $ids): bool
    {
        foreach ($ids as $id) {
            if (($this->accepted[$id]['package'] ?? null) === $package) {
                return true;
            }
        }

        return false;
    }
}
