<?php

declare(strict_types=1);

namespace App\Services\Requirements;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Requirements\Requirement;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;

/**
 * Lists of requirements, whatever holds them (docs/design.md CERT-15): what a person must have before something is
 * theirs. A list is in the order it is shown, at most {@see MOST}, of three types: an agreement the person is
 * current in, an ID check on record, and a credential (an access card assigned, a badge enrolled and used, or
 * either). It names each agreement once, and asks an ID check and a credential once each. Here a list sent is
 * checked, the agreements a list names are read, and what requires an agreement is found; whether a person meets
 * each is {@see RequirementsMet}'s.
 */
final readonly class Requirements
{
    /** The most requirements a holder has. */
    public const int MOST = 25;

    /** The field of the input that sends a list. */
    public const string FIELD = 'requirements';

    /**
     * Check a list sent, in the caller's transaction: each agreement it names is a document on record that must be
     * signed and is not retired, read under a shared lock held to the commit, the one its retirement and the
     * clearing of its signing wait on, so an agreement checked is never retired before the list is written. Its
     * shape, each agreement once and each other type once, is the input's rules'.
     *
     * @param  list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>  $sent  The list, in order, as validated.
     * @return list<RequirementToSet>|Refusal The list, in the order sent; a refusal with code `unknownReference`
     *                                        naming `requirements.N.documentId` for an id that names no agreement in
     *                                        use, in the same words whatever the reason.
     */
    public function checked(array $sent): array|Refusal
    {
        $ids = [];
        foreach ($sent as $item) {
            if ($item['documentId'] !== null) {
                $ids[] = $item['documentId'];
            }
        }
        /** @var array<string, Document> $found */
        $found = [];
        if ($ids !== []) {
            foreach (Document::query()->whereIn('public_id', array_values(array_unique($ids)))->where('signing', true)->whereNull('retired_at')->orderBy('id')->sharedLock()->get() as $document) {
                $found[$document->public_id] = $document;
            }
        }
        $requirements = [];
        foreach ($sent as $index => $item) {
            $document = $item['documentId'] === null ? null : ($found[$item['documentId']] ?? null);
            if ($item['documentId'] !== null && $document === null) {
                return new Refusal(
                    RefusalCode::UnknownReference,
                    'That names no agreement in use. Choose one from the list.',
                    self::FIELD.' names a document that is not on record, need not be signed, or is retired.',
                    [self::FIELD.".{$index}.documentId" => 'No agreement in use has this id.'],
                );
            }
            $requirements[] = new RequirementToSet($item['type'], $document, $item['accepts']);
        }

        return $requirements;
    }

    /**
     * The agreements some requirements name, in one statement.
     *
     * @param  list<Requirement>  $requirements  The requirements.
     * @return array<int, Document> By the document's row key.
     */
    public function agreementsOf(array $requirements): array
    {
        $keys = [];
        foreach ($requirements as $requirement) {
            if ($requirement->document_id !== null) {
                $keys[$requirement->document_id] = $requirement->document_id;
            }
        }
        $documents = [];
        foreach ($keys === [] ? [] : Document::query()->whereKey(array_values($keys))->get() as $document) {
            $documents[$document->id] = $document;
        }

        return $documents;
    }

    /**
     * The first certification not deleted, by its name, that requires an agreement; null where none does. Read
     * under the lock on the agreement its retirement or the clearing of its signing takes, which a write of a list
     * that names it waits on ({@see checked()}), so a list written meanwhile counts.
     *
     * @param  Document  $agreement  The agreement, locked to be written.
     */
    public function firstRequiring(Document $agreement): ?Certification
    {
        return Certification::query()->whereNull('retired_at')
            ->whereIn('id', Requirement::query()->where('document_id', $agreement->id)->whereNotNull('certification_id')->select('certification_id'))
            ->orderBy('name')->orderBy('id')->first();
    }
}
