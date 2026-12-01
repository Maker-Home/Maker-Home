<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiPool;
use App\ApiClient\ProfileField;
use App\ApiClient\Refusal;

/**
 * One profile field as the API's list answers it (listProfileFields), found by its key, for the field's
 * page, which is its form: the API reads no single field, so its pages are read in turn until the field is on one. A
 * field on no page, a deleted one or a key that names none, is not found.
 */
final readonly class ProfileFieldOnList
{
    /** The largest page the API gives. */
    private const int PAGE = 100;

    /** The most pages read before the field is taken as not found. */
    private const int PAGES = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The field.
     *
     * @param  string  $profileFieldKey  Its key.
     * @return ProfileField|Refusal|null The field; the API's refusal of the list; null when no page holds it.
     */
    public function find(string $profileFieldKey): ProfileField|Refusal|null
    {
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $fields = $this->pool->listProfileFields($cursor, self::PAGE)->answer();
            if ($fields instanceof Refusal) {
                return $fields;
            }
            foreach ($fields->items as $field) {
                if ($field->key === $profileFieldKey) {
                    return $field;
                }
            }
            $cursor = $fields->nextCursor;
            if ($cursor === null) {
                return null;
            }
        }

        return null;
    }
}
