<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Documents\DocumentForAudience;

/**
 * Which of some documents a caller reads by their audience (docs/design.md CNT-1, CNT-2), the rule of
 * {@see DocumentBook::refusalToRead()} without a steward's own reading, asked once for each audience among them.
 * It stands apart from the book so that the lists a course and a certification carry ({@see AttachedDocuments})
 * ask the same rule, and the book answers through it.
 */
final readonly class ReadableDocuments
{
    /**
     * @param  PermissionAnswer  $permissions  Whether a caller reads every document, or reaches one for a set.
     * @param  DocumentVersions  $versions  Who each document is for.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private DocumentVersions $versions,
    ) {}

    /**
     * Whether the caller reads every document, retired ones and those for any set included: they hold the
     * permission to read every document, or to manage documents, for every record, live now.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEvery(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MessagesDocumentViewAll) === true
            || $this->permissions->holdsForEveryRecord($caller, Permission::MessagesDocumentManage) === true;
    }

    /**
     * Of some documents, those the caller reads by their audience: every one to a caller who reads every
     * document, a retired one to nobody else, one for everyone to anyone, and one for a set to a caller the
     * permission function reaches by the permission to read documents, asked once for each set.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Document>  $documents  The documents.
     * @param  array<int, DocumentVersion>  $current  The version each stands at, by its row key.
     * @return list<Document> Those the caller may read, in the order given.
     */
    public function among(Caller $caller, array $documents, array $current): array
    {
        if ($documents === [] || $this->readsEvery($caller)) {
            return $documents;
        }
        $scoped = ! TokenChoice::admits($caller, Permission::MessagesDocumentRead, false);
        $reached = [];

        return array_values(array_filter($documents, function (Document $document) use ($caller, $current, $scoped, &$reached): bool {
            if ($document->retired_at !== null) {
                return false;
            }
            $audience = $this->versions->audienceOf($document, $current[$document->id]);
            if ($audience === null) {
                return true;
            }

            return ! $scoped && ($reached[$audience->key->value.'/'.$audience->recordId] ??= $this->permissions->forRecord($caller, Permission::MessagesDocumentRead, new DocumentForAudience($document, $current[$document->id], $audience)) === true);
        }));
    }
}
