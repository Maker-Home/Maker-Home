<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/new`: the form that creates a page (docs/design.md CNT-1, createDocument), empty, shown to
 * members in good standing until another audience is chosen ({@see PageForm}). It carries an idempotency
 * key ({@see IdempotencyKeys}), so a second press creates no second page. Its files are added once it is
 * created, from its own page.
 */
final readonly class ShowCreatePage
{
    /**
     * @param  PageForm  $form  The form.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private PageForm $form,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        return $this->form->draw(null, PageInput::blank(), false, $this->keys->forForm($request, PageForm::FORM), null);
    }
}
