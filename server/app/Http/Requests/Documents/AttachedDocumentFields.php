<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Services\Documents\AttachedDocuments;
use App\Support\Api\InputIdNames;

/**
 * The list of the documents a program or a certification carries, as a change of either sends it (docs/design.md
 * CNT-7): sent whole, in the order shown, at most {@see AttachedDocuments::MOST}, each a public id and none
 * twice. What each id names is checked by {@see AttachedDocuments::checked()}.
 */
final class AttachedDocumentFields
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the list, which may be left out.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            AttachedDocuments::FIELD => ['sometimes', 'list', 'max:'.AttachedDocuments::MOST],
            AttachedDocuments::FIELD.'.*' => ['string', self::ID_PATTERN, 'distinct'],
        ];
    }

    /**
     * The list as validated; null where it was not sent.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @return ?list<string>
     */
    public static function ids(ApiRequest $request): ?array
    {
        $ids = $request->validated(AttachedDocuments::FIELD);

        return is_array($ids) ? array_values(array_map('strval', $ids)) : null;
    }
}
