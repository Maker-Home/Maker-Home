<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;

/**
 * An API refusal as a page shows it (docs/design.md API-3): the code, which a page may act on, the
 * message for the person, the message for each form field at fault, and for a missing permission the
 * permission's key (PRM-8, R238), which a page shows under the message. The developer's message is not
 * here, so no page can show it: App\Services\Api\RefusalsForPeople logs it.
 */
final readonly class ShownRefusal
{
    /**
     * @param  string  $code  The refusal's code, from the contract's catalogue.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  Each field at fault and what is wrong with it; empty when none is.
     * @param  ?string  $permission  The key of the permission that was missing, as the API names it for
     *                               the code `permissionMissing`; null for every other refusal.
     */
    public function __construct(
        public string $code,
        public string $message,
        public array $fields = [],
        public ?string $permission = null,
    ) {}

    /**
     * The refusal as a person may see it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    public static function of(Refusal $refusal): self
    {
        return new self($refusal->error->code, $refusal->error->message, $refusal->error->fields, $refusal->error->permission);
    }

    /**
     * The code as the catalogue's case.
     *
     * @return ?RefusalCode Null for a code this frontend's client does not know, which a newer server
     *                      may send.
     */
    public function knownCode(): ?RefusalCode
    {
        return RefusalCode::tryFrom($this->code);
    }

    /**
     * Whether the refusal names a field.
     *
     * @param  string  $fieldName  The field, as the operation names it.
     */
    public function concerns(string $fieldName): bool
    {
        return array_key_exists($fieldName, $this->fields);
    }
}
