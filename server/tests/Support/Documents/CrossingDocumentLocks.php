<?php

declare(strict_types=1);

namespace Tests\Support\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Closure;

/**
 * The lock every change to a document takes, with a change that crosses, as the roles' lock is crossed in its own
 * tests: the crossing change runs once, the first time the lock is asked for a caller, just before it is taken. So it stands
 * for another change that committed after the operation's step for records asked the permission function and
 * before this change held the row, and a change that judged the caller only on what the step saw would act on a
 * document that is no longer the one judged.
 */
final class CrossingDocumentLocks implements DocumentLocks
{
    /** @var ?Closure(): void The crossing change, until it has run. */
    private ?Closure $crossing;

    /**
     * @param  DocumentLocks  $locks  The real lock.
     * @param  Closure(): void  $crossing  The change that crosses.
     */
    public function __construct(
        private readonly DocumentLocks $locks,
        Closure $crossing,
    ) {
        $this->crossing = $crossing;
    }

    /**
     * Run the crossing change the first time the lock is taken for a caller, the write's own lock after the
     * check of its tag took the row, then take the real lock.
     *
     * @param  Document  $document  The document.
     * @param  ?Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission the operation declares, or its every-record key and mine twin.
     */
    #[\Override]
    public function lockForUpdate(Document $document, ?Caller $caller, Permission|array $permission): Document|Refusal
    {
        if ($this->crossing !== null && $caller !== null) {
            $crossing = $this->crossing;
            $this->crossing = null;
            $crossing();
        }

        return $this->locks->lockForUpdate($document, $caller, $permission);
    }
}
