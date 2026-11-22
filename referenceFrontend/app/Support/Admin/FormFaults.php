<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;

/**
 * What the last form sent on an admin page left for the page drawn after it (docs/design.md API-3): the
 * API's refusal, for the one form it answered, and the sentence that says an action was done. A form
 * that is refused sends the browser back to its page with these flashed, so the page shows the refusal
 * in the API's own words beside that form and marks each field the refusal names. A refusal that names
 * no form (an action answered by {@see AdminAnswers::back()}, such as a reset of
 * the second factor sent from the person's page) is the page's own: it is shown at the top of the page,
 * beside the sentence that says an action was done (admin.shared.done), and beside no form. Both are
 * kept under the keys every screen uses ({@see AdminFeedback}).
 */
final readonly class FormFaults
{
    /**
     * @param  ?string  $form  The form that was refused, or sent back to add or remove a row
     *                         ({@see AdminFeedback::sentBack()}), so that it is drawn with what was typed;
     *                         null when none was, or the refusal named none.
     * @param  ?ShownRefusal  $refusal  The refusal, of that form or of the page.
     * @param  ?string  $done  What was done, for the person; null when nothing was.
     */
    public function __construct(
        public ?string $form = null,
        public ?ShownRefusal $refusal = null,
        public ?string $done = null,
    ) {}

    /**
     * What the session flashed for this page.
     *
     * @param  Session  $session  The browser's session.
     */
    public static function fromSession(Session $session): self
    {
        $done = $session->get(AdminFeedback::DONE);
        $stored = $session->get(AdminFeedback::REFUSAL);
        $kept = is_array($stored) ? $stored : null;
        $form = AdminFeedback::formOf($kept);
        $refusal = AdminFeedback::refusalFrom($kept);
        $sentBack = $session->get(AdminFeedback::SENT_BACK);
        if ($refusal === null && is_string($sentBack)) {
            return new self($sentBack, null, is_string($done) ? $done : null);
        }

        return new self($refusal === null ? null : $form, $refusal, is_string($done) ? $done : null);
    }

    /**
     * The refusal that named no form, which the page shows at its top.
     *
     * @return ?ShownRefusal Null when there is none, or the refusal answered a form.
     */
    public function pageRefusal(): ?ShownRefusal
    {
        return $this->form === null ? $this->refusal : null;
    }

    /**
     * The refusal to show beside one form.
     *
     * @param  string  $form  The form's name.
     * @return ?ShownRefusal Null when that form was not refused.
     */
    public function refusalFor(string $form): ?ShownRefusal
    {
        return $this->form === $form ? $this->refusal : null;
    }

    /**
     * What is wrong with one field of one form.
     *
     * @param  string  $form  The form's name.
     * @param  string  $field  The field, as the operation names it (`postalAddress.city`).
     * @return ?string Null when the refusal names nothing wrong with it.
     */
    public function fieldFor(string $form, string $field): ?string
    {
        $refusal = $this->refusalFor($form);

        return $refusal?->fields[$field] ?? null;
    }
}
