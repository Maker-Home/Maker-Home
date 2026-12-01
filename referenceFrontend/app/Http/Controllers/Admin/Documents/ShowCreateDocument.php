<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/new`: a new document's page (docs/design.md CNT-1, CNT-7, D317, createDocument), the
 * document's page drawn with no document ({@see DocumentForm::drawNew()}), which the list's New document
 * leads to: "New document" under the record head, with Back alone to the list and Create, its text written
 * in the editor, empty, for members in good standing until another audience is chosen, and shown in the
 * menu until its tick is taken off. Without the permission to make a document its fields and Create are
 * drawn disabled with the kit's sentence, or, for a person who manages agreements, the words that say who
 * makes one. It carries an idempotency key ({@see IdempotencyKeys}), so a second press creates no second
 * document. Its files are added once it is created, from its own page.
 */
final readonly class ShowCreateDocument
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  DocumentForm  $form  The form.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private CurrentPerson $access,
        private DocumentForm $form,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();

        return $this->form->drawNew(DocumentInput::blank(), false, $this->keys->forForm($request, DocumentForm::FORM));
    }
}
