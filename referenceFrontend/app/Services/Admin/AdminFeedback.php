<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;

/**
 * What a form says on the page it sends the browser back to: the API's refusal, in its own words and
 * with each field at fault, or a sentence that the change was made. Each is flashed in the session for
 * the next request and gone after it. A secret is never put here: a form's secret fields are not kept as
 * old input either (each controller leaves them out).
 *
 * It is the one place these are kept and read, for every screen of every face: the two session keys
 * below are the only ones, every answer helper writes through {@see refused()} and {@see done()}, and
 * every page reads through {@see refusal()} and {@see notice()}, or {@see FormFaults}
 * for a page of several forms, which reads the same keys. A refusal may name the form it answered, so a
 * page of several forms shows it beside that one.
 */
final readonly class AdminFeedback
{
    /** The session key of a refusal to show. */
    public const string REFUSAL = 'admin.refusal';

    /** The session key of a sentence that the change was made. */
    public const string DONE = 'admin.done';

    /** The session key under which an answer is kept for the next page, by its name. */
    public const string KEPT = 'admin.kept';

    /** The session key of a form sent back to add or remove a row (App\Support\Kit\Repeater), by its name. */
    public const string SENT_BACK = 'admin.sentBack';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Show a refusal on the next page.
     *
     * @param  ShownRefusal  $refusal  The refusal as a person may see it.
     * @param  ?string  $form  The form it answered, on a page of several; null for the page's one.
     */
    public function refused(ShownRefusal $refusal, ?string $form = null): void
    {
        $this->session->flash(self::REFUSAL, [...($form === null ? [] : ['form' => $form]), 'code' => $refusal->code, 'message' => $refusal->message, 'fields' => $refusal->fields, ...($refusal->permission === null ? [] : ['permission' => $refusal->permission])]);
    }

    /**
     * Draw a form again on the next page with what was typed, after a press of Add or Remove that saved
     * nothing (App\Support\Kit\Repeater), as a refusal draws it but with no refusal.
     *
     * @param  string  $form  The form's name on its page.
     */
    public function sentBack(string $form): void
    {
        $this->session->flash(self::SENT_BACK, $form);
    }

    /**
     * Say on the next page that the change was made.
     *
     * @param  string  $sentence  What was done, in the project's words.
     */
    public function done(string $sentence): void
    {
        $this->session->flash(self::DONE, $sentence);
    }

    /**
     * The refusal flashed for this page.
     *
     * @return ?ShownRefusal Null when there is none.
     */
    public function refusal(): ?ShownRefusal
    {
        $kept = $this->session->get(self::REFUSAL);

        return self::refusalFrom(is_array($kept) ? $kept : null);
    }

    /**
     * A refusal as {@see refused()} flashes it, read back.
     *
     * @param  ?array<array-key, mixed>  $kept  What the session holds under {@see REFUSAL}, when it holds an
     *                                          array: `code`, `message`, `fields`, and `permission` and `form` where given.
     * @return ?ShownRefusal Null when it is not one.
     */
    public static function refusalFrom(?array $kept): ?ShownRefusal
    {
        if ($kept === null || ! is_string($kept['code'] ?? null) || ! is_string($kept['message'] ?? null) || ! is_array($kept['fields'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ($kept['fields'] as $fieldName => $fieldMessage) {
            if (is_string($fieldName) && is_string($fieldMessage)) {
                $fields[$fieldName] = $fieldMessage;
            }
        }

        return new ShownRefusal($kept['code'], $kept['message'], $fields, is_string($kept['permission'] ?? null) ? $kept['permission'] : null);
    }

    /**
     * The form a refusal flashed for this page answered.
     *
     * @param  ?array<array-key, mixed>  $kept  What the session holds under {@see REFUSAL}, when it holds an array.
     * @return ?string Null when it named none.
     */
    public static function formOf(?array $kept): ?string
    {
        return is_string($kept['form'] ?? null) ? $kept['form'] : null;
    }

    /**
     * The sentence flashed for this page.
     *
     * @return ?string Null when there is none.
     */
    public function notice(): ?string
    {
        $kept = $this->session->get(self::DONE);

        return is_string($kept) ? $kept : null;
    }

    /**
     * Keep an answer the API gave for the next page to show, such as a preview. Never a secret.
     *
     * @param  string  $name  What it is, as the next page asks for it.
     * @param  array<array-key, mixed>  $values  The answer's fields, or its records.
     */
    public function keep(string $name, array $values): void
    {
        $this->session->flash(self::KEPT.'.'.$name, $values);
    }

    /**
     * An answer kept for this page.
     *
     * @param  string  $name  What it is.
     * @return ?array<string, string|null> Null when none was kept.
     */
    public function kept(string $name): ?array
    {
        $kept = $this->session->get(self::KEPT.'.'.$name);
        if (! is_array($kept)) {
            return null;
        }
        $values = [];
        foreach ($kept as $field => $value) {
            $values[(string) $field] = is_string($value) ? $value : null;
        }

        return $values;
    }
}
