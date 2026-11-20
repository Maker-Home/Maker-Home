<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Http\Response;

/**
 * Who the documents' screens open for (docs/design.md CNT-7, AGR-1): a person whose role reads every
 * document, and a person whose role manages agreements, since an agreement is a document that must be
 * signed and these screens are the one place it is written. The list and the reads answer anyone what
 * they may read, so a screen opens only through a role whose powers count now
 * ({@see AdminAnswers::unlessRoleGives()}); a person who manages agreements and reads no document as an
 * admin is read what everyone is, the agreements among it.
 */
final readonly class DocumentScreen
{
    /**
     * @param  AdminAnswers  $pages  The refused page.
     * @param  CurrentPerson  $person  The permissions the person's roles give.
     */
    public function __construct(
        private AdminAnswers $pages,
        private CurrentPerson $person,
    ) {}

    /**
     * The refused page of a documents' screen, or null where it opens.
     *
     * @param  string  $title  The screen's title.
     */
    public function unopened(string $title): ?Response
    {
        $permission = ! $this->person->holds(PermissionKey::MessagesDocumentViewAll) && $this->person->holds(PermissionKey::MembersAgreementManage)
            ? PermissionKey::MembersAgreementManage
            : PermissionKey::MessagesDocumentViewAll;

        return $this->pages->unlessRoleGives($permission, $title);
    }
}
