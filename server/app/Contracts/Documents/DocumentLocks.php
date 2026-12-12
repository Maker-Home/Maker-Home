<?php

declare(strict_types=1);

namespace App\Contracts\Documents;

use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The lock on a document that every change to it takes (docs/design.md CNT-4, CNT-7, PRM-11): its versions, its
 * properties, its signing, its files and its retirement. The permission an operation declares was asked of the
 * document as the path found it, before the lock; a change that committed meanwhile, such as signing turned on,
 * may have changed who writes it. So the caller is asked again, of the locked row, the same question through the
 * same permission function, and refused as the step refuses. The documents part binds it.
 */
interface DocumentLocks
{
    /**
     * Take the lock on a document until the transaction ends, and ask again whether the caller may write it as
     * it now stands.
     *
     * @param  Document  $document  The document.
     * @param  ?Caller  $caller  Who is calling; null for the system's own act, which nobody's permission bounds.
     * @param  Permission|list<Permission>  $permission  The permission the operation declares, or its every-record key
     *                                                   and its mine twin, either one answering.
     * @return Document|Refusal The locked row; the permission function's refusal where the caller may not write it now.
     */
    public function lockForUpdate(Document $document, ?Caller $caller, Permission|array $permission): Document|Refusal;
}
