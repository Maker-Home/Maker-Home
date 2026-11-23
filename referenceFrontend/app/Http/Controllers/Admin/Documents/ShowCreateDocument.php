<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/new`: the page that creates a document (docs/design.md CNT-1, CNT-7, createDocument),
 * at the full width, its text written in the editor, empty, for members in good standing until another
 * audience is chosen, and shown in the menu until its tick is taken off ({@see DocumentForm}). It carries an idempotency key ({@see IdempotencyKeys}), so a
 * second press creates no second document. Its files are added once it is created, from its own page.
 */
final readonly class ShowCreateDocument
{
    /**
     * @param  DocumentForm  $form  The form.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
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
        return $this->form->draw(null, DocumentInput::blank(), false, $this->keys->forForm($request, DocumentForm::FORM), null);
    }
}
