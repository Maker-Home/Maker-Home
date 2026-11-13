<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Session\Session;

/**
 * What an admin form says on the page it sends the browser back to: the API's refusal, in its own
 * words and with each field at fault, or a sentence that the change was made. Each is flashed in the
 * session for the next request and gone after it. A secret is never put here: a form's secret fields
 * are not kept as old input either (each controller leaves them out).
 */
final readonly class AdminFeedback
{
    /** The session key of a refusal to show. */
    public const string REFUSAL = 'admin.refusal';

    /** The session key of a sentence that the change was made. */
    public const string NOTICE = 'admin.notice';

    /** The session key under which an answer is kept for the next page, by its name. */
    public const string KEPT = 'admin.kept';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Show a refusal on the next page.
     *
     * @param  ShownRefusal  $refusal  The refusal as a person may see it.
     */
    public function refused(ShownRefusal $refusal): void
    {
        $this->session->flash(self::REFUSAL, ['code' => $refusal->code, 'message' => $refusal->message, 'fields' => $refusal->fields]);
    }

    /**
     * Say on the next page that the change was made.
     *
     * @param  string  $sentence  What was done, in the project's words.
     */
    public function done(string $sentence): void
    {
        $this->session->flash(self::NOTICE, $sentence);
    }

    /**
     * The refusal flashed for this page.
     *
     * @return ?ShownRefusal Null when there is none.
     */
    public function refusal(): ?ShownRefusal
    {
        $kept = $this->session->get(self::REFUSAL);
        if (! is_array($kept) || ! is_string($kept['code'] ?? null) || ! is_string($kept['message'] ?? null) || ! is_array($kept['fields'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ($kept['fields'] as $fieldName => $fieldMessage) {
            if (is_string($fieldMessage)) {
                $fields[(string) $fieldName] = $fieldMessage;
            }
        }

        return new ShownRefusal($kept['code'], $kept['message'], $fields);
    }

    /**
     * The sentence flashed for this page.
     *
     * @return ?string Null when there is none.
     */
    public function notice(): ?string
    {
        $kept = $this->session->get(self::NOTICE);

        return is_string($kept) ? $kept : null;
    }

    /**
     * Keep an answer the API gave for the next page to show, such as a preview. Never a secret.
     *
     * @param  string  $name  What it is, as the next page asks for it.
     * @param  array<string, string|null>  $values  The answer's fields.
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
