<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalKind;

/**
 * The one envelope for an expected no (docs/codingStandards.md, Answers, failures and guards).
 *
 * A function that can refuse declares it in its return type (`true|Refusal`, `Membership|Refusal`) and
 * returns one of these; it never throws for an answer the caller should expect. The `code` is the
 * stable string the API returns unchanged. The `message` is for the person. The `devMessage` leaves
 * the server too, so it is written for a stranger: it never says whether another record exists and
 * never carries a query, a path or a secret (API-3). `fields` names, for each input field at fault,
 * what is wrong with it.
 */
final readonly class Refusal
{
    /**
     * @param  RefusalCode  $code  The code of this refusal.
     * @param  string  $message  What the person is told.
     * @param  string  $devMessage  What the developer who called is told.
     * @param  array<string, string>  $fields  Input field name to what is wrong with it.
     */
    public function __construct(
        public RefusalCode $code,
        public string $message,
        public string $devMessage,
        public array $fields = [],
    ) {}

    /**
     * The code as the API writes it.
     */
    public function codeText(): string
    {
        return $this->code->value;
    }

    /**
     * The kind of refusal, from the code.
     */
    public function kind(): RefusalKind
    {
        return $this->code->kind();
    }
}
