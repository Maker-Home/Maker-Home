<?php

declare(strict_types=1);

namespace App\Http\Requests\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Http\Requests\ApiRequest;
use App\Services\Requirements\Requirements;
use App\Support\Api\InputIdNames;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules of a list of requirements as a write sends it, whatever holds it (CERT-15, ACC-30), and
 * the words that say what each item's field is for, stated once for every write that takes a list.
 *
 * A list holds at most {@see Requirements::MOST}; an agreement names its document and no other type names
 * one; a credential says which it accepts and no other type says so; each agreement is named once, and the ID
 * check and a credential are asked once each. A holder that lists no credential, an area, refuses one.
 */
final class RequirementFields
{
    /** The name of the schema of a requirement sent, in the contract. */
    public const string SCHEMA = 'requirementInput';

    /** What a requirement's type is for. */
    public const string TYPE_WORDS = 'What it asks: an agreement the person is current in, an ID check on record, or a credential of theirs.';

    /** What a requirement's agreement is for. */
    public const string DOCUMENT_WORDS = 'The agreement, by its document\'s id: sent with the type agreement and with no other. Any agreement in use may be named. One not on record, that need not be signed or that is retired is refused with unknownReference.';

    /** What a requirement's credential is for. */
    public const string ACCEPTS_WORDS = 'Which credential meets it: an access card assigned to the person, a badge they enrolled that has been scanned and accepted, or either. Sent with the type credential and with no other.';

    /** The shape of a document's id. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the list, which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            Requirements::FIELD => ['sometimes', 'list', 'max:'.Requirements::MOST],
            Requirements::FIELD.'.*' => ['array:type,documentId,accepts'],
            Requirements::FIELD.'.*.type' => ['required', Rule::enum(RequirementType::class)],
            Requirements::FIELD.'.*.documentId' => ['sometimes', 'string', self::ID_PATTERN],
            Requirements::FIELD.'.*.accepts' => ['sometimes', Rule::enum(CredentialAccepts::class)],
        ];
    }

    /**
     * The checks of the list the rules cannot state, each keyed by the field it can fail: an agreement names its
     * document and no other type does, a credential says which it accepts and no other type does, each agreement
     * is named once, and the ID check and a credential are asked once each. Where the holder lists no credential,
     * one sent is refused at its type, and what it accepts is not also reported.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  bool  $credentials  Whether the holder may list a credential.
     * @return array<string, \Closure(Validator): void>
     */
    public static function after(ApiRequest $request, bool $credentials): array
    {
        $sent = $request->input(Requirements::FIELD);
        $items = [];
        foreach (is_array($sent) ? $sent : [] as $index => $item) {
            if (is_array($item) && is_string($item['type'] ?? null) && RequirementType::tryFrom($item['type']) !== null) {
                $items[Requirements::FIELD.".{$index}"] = [RequirementType::from($item['type']), $item];
            }
        }

        return [
            Requirements::FIELD => static function (Validator $validator) use ($items, $credentials): void {
                $types = [];
                foreach ($items as $field => [$type]) {
                    if ($type === RequirementType::Credential && ! $credentials) {
                        $validator->errors()->add("{$field}.type", 'An area does not list a credential.');
                    } elseif ($type !== RequirementType::Agreement) {
                        $types[] = $type->value;
                    }
                }
                if (count($types) !== count(array_unique($types))) {
                    $validator->errors()->add(Requirements::FIELD, $credentials ? 'An ID check and a credential are each asked once.' : 'The ID check is asked once.');
                }
            },
            Requirements::FIELD.'.*.documentId' => static function (Validator $validator) use ($items): void {
                $documents = [];
                foreach ($items as $field => [$type, $item]) {
                    if (array_key_exists('documentId', $item) !== ($type === RequirementType::Agreement)) {
                        $validator->errors()->add("{$field}.documentId", $type === RequirementType::Agreement ? 'An agreement names its document.' : 'Only an agreement names a document.');
                    } elseif (is_string($item['documentId'] ?? null)) {
                        if (in_array($item['documentId'], $documents, true)) {
                            $validator->errors()->add("{$field}.documentId", 'Each agreement is named once.');
                        }
                        $documents[] = $item['documentId'];
                    }
                }
            },
            Requirements::FIELD.'.*.accepts' => static function (Validator $validator) use ($items, $credentials): void {
                foreach ($items as $field => [$type, $item]) {
                    if ($type === RequirementType::Credential && ! $credentials) {
                        continue;
                    }
                    if (array_key_exists('accepts', $item) !== ($type === RequirementType::Credential)) {
                        $validator->errors()->add("{$field}.accepts", $type === RequirementType::Credential ? 'A credential says which it accepts.' : 'Only a credential says which it accepts.');
                    }
                }
            },
        ];
    }

    /**
     * The list a body sent, in order; null where it sent none.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>
     */
    public static function requirements(ApiRequest $request): ?array
    {
        $sent = $request->validated(Requirements::FIELD);
        if (! is_array($sent)) {
            return null;
        }
        $requirements = [];
        foreach ($sent as $item) {
            $item = (array) $item;
            $requirements[] = [
                'type' => RequirementType::from((string) $item['type']),
                'documentId' => is_string($item['documentId'] ?? null) ? $item['documentId'] : null,
                'accepts' => is_string($item['accepts'] ?? null) ? CredentialAccepts::from($item['accepts']) : null,
            ];
        }

        return $requirements;
    }
}
