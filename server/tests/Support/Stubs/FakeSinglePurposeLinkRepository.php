<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Single-purpose links for a test: each issue answers a new secret of its own and is kept, so a test reads
 * which link went with which record; or every issue is refused with a code the contract names.
 */
final class FakeSinglePurposeLinkRepository implements SinglePurposeLinkRepository
{
    /** @var array<string, array{type: SinglePurposeLinkType, recordId: string}> Each link issued, by its secret. */
    public array $issued = [];

    /** @var array<string, PublicId> The link each session was exchanged from, by the session's public id. */
    public array $exchanged = [];

    /** @var list<array{type: SinglePurposeLinkType, recordId: string, personId: int}> Each move of a record's links to a person, in order. */
    public array $moved = [];

    /** The code every issue is refused with; null to issue. */
    private ?RefusalCode $refusing = null;

    /**
     * Refuse every issue from now on.
     *
     * @param  RefusalCode  $code  `unavailable` or `notFound`.
     *
     * @throws \InvalidArgumentException For a code the contract does not name.
     */
    public function refuseWith(RefusalCode $code): void
    {
        if (! in_array($code, [RefusalCode::Unavailable, RefusalCode::NotFound], true)) {
            throw new \InvalidArgumentException("A link is never refused with {$code->value}.");
        }
        $this->refusing = $code;
    }

    /**
     * Issue a link.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record it is for.
     */
    #[\Override]
    public function issue(SinglePurposeLinkType $type, string $recordId): string|Refusal
    {
        if ($this->refusing !== null) {
            return new Refusal($this->refusing, 'The link cannot be made now.', 'The fake single-purpose links refuse.');
        }
        $secret = 'sampleLinkSecret'.(count($this->issued) + 1).bin2hex(random_bytes(8));
        $this->issued[$secret] = ['type' => $type, 'recordId' => $recordId];

        return $secret;
    }

    /**
     * The link a session was exchanged from, as the test said.
     *
     * @param  PublicId  $signInSessionId  The session's public id.
     */
    #[\Override]
    public function findLinkId(PublicId $signInSessionId): ?PublicId
    {
        return $this->exchanged[$signInSessionId->value] ?? null;
    }

    /**
     * Note that a record's links now go to a person.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record.
     * @param  Person  $person  The person they go to now.
     */
    #[\Override]
    public function moveToPerson(SinglePurposeLinkType $type, string $recordId, Person $person): void
    {
        $this->moved[] = ['type' => $type, 'recordId' => $recordId, 'personId' => $person->id];
    }
}
