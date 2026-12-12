<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Http\Controllers\Admin\Documents\DocumentInput;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}/documents/new`: a certification's New document
 * (docs/design.md CNT-7, PRM-5, D317, readCertification, createCertificationDocument), the document's page
 * drawn with no document ({@see DocumentForm::drawNew()}): "New document" under the record head, Back alone
 * to the certification by its name, and Create; its title, its text in the editor with Preview, and who can
 * read it, starting at the holders of this certification, as an area's steward writes a tool's procedure.
 * It asks no Type and nothing of the menu, since the server makes the document a text not in it. It
 * carries an idempotency key ({@see IdempotencyKeys}), so a second press makes no second document.
 */
final readonly class ShowCreateCertificationDocument
{
    /** The page's title where it is refused. */
    public const string TITLE = 'New document';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  DocumentForm  $form  The form.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private DocumentForm $form,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response
    {
        $this->access->token();
        $certification = $this->pool->readCertification($certificationId)->answer();
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', self::TITLE);
        }

        return $this->form->drawNew(DocumentInput::forCertification($certification->id), false, $this->keys->forForm($request, DocumentForm::FORM), $certification);
    }
}
