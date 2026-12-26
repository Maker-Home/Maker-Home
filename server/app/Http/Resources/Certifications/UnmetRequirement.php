<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One requirement a person did not meet when a certification was granted to them by hand past it
 * (CERT-15), as it stood then: its type, the agreement for an agreement, and which credential meets it for a
 * credential. Nothing of the person's records.
 */
#[Example(['type' => 'agreement', 'accepts' => null])]
final readonly class UnmetRequirement
{
    /**
     * @param  RequirementType  $type  What it asked: an agreement the person is current in, an ID check on record, or a credential of theirs.
     * @param  ?UnmetRequirementDocument  $document  The agreement, with its title as it stood; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either; null for any other type.
     */
    public function __construct(
        public RequirementType $type,
        public ?UnmetRequirementDocument $document,
        public ?CredentialAccepts $accepts,
    ) {}

    /**
     * The answer for one requirement as a grant recorded it.
     *
     * @param  array{type: string, document: ?array{id: string, title: string}, accepts: ?string}  $recorded  The requirement as recorded.
     *
     * @throws \LogicException When the recorded agreement's id is not a public id, which only a broken row can be.
     */
    public static function of(array $recorded): self
    {
        $document = null;
        if ($recorded['document'] !== null) {
            $id = PublicId::fromText($recorded['document']['id']);
            if (! $id instanceof PublicId) {
                throw new \LogicException('A grant records an agreement by its public id.');
            }
            $document = new UnmetRequirementDocument($id, $recorded['document']['title']);
        }

        return new self(RequirementType::from($recorded['type']), $document, $recorded['accepts'] === null ? null : CredentialAccepts::from($recorded['accepts']));
    }
}
