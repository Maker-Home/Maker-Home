<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;

/**
 * What the last form sent on an admin page left for the page drawn after it (docs/design.md API-3): the
 * API's refusal, for the one form it answered, and the sentence that says an action was done. A form
 * that is refused sends the browser back to its page with these flashed, so the page shows the refusal
 * in the API's own words beside that form and marks each field the refusal names.
 */
final readonly class FormFaults
{
    /** Where the refused form and its refusal are flashed. */
    public const string REFUSAL_KEY = 'adminRefusal';

    /** Where the sentence for an action done is flashed. */
    public const string DONE_KEY = 'adminDone';

    /**
     * @param  ?string  $form  The form that was refused; null when none was.
     * @param  ?ShownRefusal  $refusal  Its refusal.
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
        $done = $session->get(self::DONE_KEY);
        $stored = $session->get(self::REFUSAL_KEY);
        if (! is_array($stored) || ! is_string($stored['form'] ?? null) || ! is_string($stored['code'] ?? null)
            || ! is_string($stored['message'] ?? null) || ! is_array($stored['fields'] ?? null)) {
            return new self(done: is_string($done) ? $done : null);
        }
        $fields = [];
        foreach ($stored['fields'] as $field => $message) {
            if (is_string($field) && is_string($message)) {
                $fields[$field] = $message;
            }
        }

        return new self($stored['form'], new ShownRefusal($stored['code'], $stored['message'], $fields), is_string($done) ? $done : null);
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
