<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\People\PersonRepository;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\ResolvedCredential;
use App\Support\Access\ScannedCredential;
use App\Support\PublicIdGenerator;

/**
 * Whose a scanned text is (docs/design.md ACC-4, ACC-5, SEC-10, LOG-3): it asks the registry of
 * credentials whose the text is, reads that person if they still stand and, for a person's credential
 * that works, has the registry use it once. It answers a {@see ScannedCredential}: nobody's; a person's
 * credential that does not work now, with its reason; or a person's credential, used once, with what
 * using it also tells. {@see resolve()} finds the same and uses nothing, for an ask (ACC-14).
 *
 * The work is the same whatever the text is. Every resolver is asked every time, and the people part is
 * asked for a person by an id each time: for a text that is nobody's, a fresh random id that names
 * nobody, so the same read is made. A text that is nobody's, a credential nobody holds and a credential
 * of a person merged into another all answer nobody alike, and so does a credential of a type the caller
 * does not read (ACC-24), which is not used.
 *
 * What a caller gets is whose the credential is and whether the credential itself works, never whether
 * the person may do anything: it decides nothing, writes no record and logs nothing. A caller must
 * itself:
 * - call it inside a transaction of its own, since a credential used up by a scan (a badge's code) is
 *   claimed in the caller's transaction, and of two scans of one code at the same moment the second
 *   waits on the first's claim and answers the reason it was used once that commits;
 * - know that the credential is used whatever it then does with the answer, so it scans only when it
 *   means to act on the scan;
 * - ask whatever decides what the person may do: entry is the one decider's alone ({@see AccessDecision},
 *   P5), and a caller that is not checking entry asks its own question and never treats this answer as
 *   leave to enter;
 * - write any record and log line it keeps, holding nothing of the text.
 *
 * The text is a secret: it is passed as a sensitive parameter, and this class never logs it, keeps it,
 * or puts it in an exception's message.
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
     * @param  string  $presented  The text as it was scanned, from 1 character, a secret.
     * @param  \DateTimeImmutable  $at  The moment of the scan, in UTC.
     * @param  bool  $tellsNotice  Whether a notice the use tells is told now: true at a reader, whose display
     *                             shows it; false for a caller that shows none, as a check-in at a class,
     *                             so the notice stays owed to the next scan at a reader.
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
     * Find whose the text is and read that person, as {@see scan()} does, and use nothing: what an ask
     * finds (ACC-14). A credential that works is answered found and stays as it was, so a badge's code
     * asked about still opens at a reader afterwards, and a notice it carries stays owed. The work is the
     * same whatever the text is, as for a scan.
     *
     * @param  string  $presented  The text as it was scanned, from 1 character, a secret.
     * @param  \DateTimeImmutable  $at  The moment asked about, in UTC.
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
     * Whose the text is, with its person read: what the registry resolved, null for nobody's, beside the
     * answer for a credential that is nobody's, refused, or found and not yet used.
     *
     * @param  string  $presented  The text as it was scanned, from 1 character, a secret.
     * @param  \DateTimeImmutable  $at  The moment, in UTC.
     * @param  ?list<AccessCredentialType>  $types  The types the caller reads; null for every type.
     * @return array{0: ?ResolvedCredential, 1: ScannedCredential}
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
