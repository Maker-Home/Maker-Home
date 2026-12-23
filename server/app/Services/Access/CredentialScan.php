<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\People\PersonRepository;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\ResolvedCredential;
use App\Support\Access\ScannedCredential;
use App\Support\PublicIdGenerator;

/**
 * Whose a scanned text is (ACC-4, ACC-5, SEC-10, LOG-3): asks the registry of credentials, reads that
 * person if they still stand and, for a scan, has the registry use a credential that works once.
 *
 * The work is the same whatever the text is: every resolver is asked every time, and the people part is
 * asked for a person by an id each time, a fresh random id for a text that is nobody's, so a text that is
 * nobody's, a credential nobody holds, one of a person merged into another and one of a type the caller
 * does not read (ACC-24) answer nobody alike and take the same time. It answers whose the credential is
 * and whether the credential itself works, never whether the person may do anything: entry is the one
 * decider's alone (P5), and this class decides nothing, writes no record and logs nothing. A credential
 * used up by a scan is claimed in the caller's transaction, so of two scans of one code at the same
 * moment the second waits on the first's claim and is refused as used once that commits, and the
 * credential is used whatever the caller then does with the answer. The text is a secret: it is passed
 * as a sensitive parameter and never logged, kept or put in an exception's message.
 */
final readonly class CredentialScan
{
    /**
     * @param  CredentialResolvers  $resolvers  Whose a credential is, and its use.
     * @param  PersonRepository  $people  A person who stands, by their id.
     * @param  PublicIdGenerator  $ids  The id asked for where a credential belongs to nobody.
     */
    public function __construct(
        private CredentialResolvers $resolvers,
        private PersonRepository $people,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Find whose the text is, read that person, and use the credential once where it works.
     *
     * @param  string  $presented  The text as scanned, from 1 character, a secret.
     * @param  \DateTimeImmutable  $at  In UTC.
     * @param  bool  $tellsNotice  Whether a notice the use tells is told now: true at a reader, whose display
     *                             shows it; false for a caller that shows none, as a check-in, so the notice
     *                             stays owed to the next scan at a reader.
     * @param  ?list<AccessCredentialType>  $types  The types the caller reads, a credential of any other
     *                                              type answered as nobody's and not used; null for every type.
     *
     * @throws \InvalidArgumentException When no text is given.
     */
    public function scan(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at, bool $tellsNotice = true, ?array $types = null): ScannedCredential
    {
        [$resolved, $found] = $this->find($presented, $at, $types);
        if ($resolved === null || $found->person === null || $found->refusal !== null) {
            return $found;
        }
        $use = $this->resolvers->useOnce($resolved, $at, $tellsNotice);
        $person = $found->person;

        return $use->refusal === null
            ? ScannedCredential::used($person, $resolved->type, $use->notice, $resolved->credentialKey)
            : ScannedCredential::refused($person, $resolved->type, $use->refusal, $resolved->credentialKey);
    }

    /**
     * Find whose the text is and read that person, and use nothing, for an ask (ACC-14): a credential that
     * works stays as it was, so a badge's code asked about still opens at a reader afterwards, and a notice
     * it carries stays owed.
     *
     * @param  string  $presented  The text as scanned, from 1 character, a secret.
     * @param  \DateTimeImmutable  $at  In UTC.
     * @param  ?list<AccessCredentialType>  $types  The types the caller reads, a credential of any other
     *                                              type answered as nobody's; null for every type.
     *
     * @throws \InvalidArgumentException When no text is given.
     */
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at, ?array $types = null): ScannedCredential
    {
        return $this->find($presented, $at, $types)[1];
    }

    /**
     * Whose the text is, with its person read.
     *
     * @param  ?list<AccessCredentialType>  $types  Null for every type.
     * @return array{0: ?ResolvedCredential, 1: ScannedCredential} What the registry resolved, null for nobody's, beside the answer for a credential that is nobody's, refused, or found and not used yet.
     *
     * @throws \InvalidArgumentException When no text is given.
     */
    private function find(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at, ?array $types): array
    {
        $resolved = $this->resolvers->resolve($presented, $at, $types);
        $person = $this->people->find(($resolved === null ? $this->ids->next() : $resolved->personId)->value);
        if ($person === null || $resolved === null) {
            return [null, ScannedCredential::nobody()];
        }
        if ($resolved->refusal !== null) {
            return [$resolved, ScannedCredential::refused($person, $resolved->type, $resolved->refusal, $resolved->credentialKey)];
        }

        return [$resolved, ScannedCredential::found($person, $resolved->type, $resolved->credentialKey)];
    }
}
