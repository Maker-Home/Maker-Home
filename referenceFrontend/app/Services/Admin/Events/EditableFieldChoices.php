<?php

declare(strict_types=1);

namespace App\Services\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EditableField;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Events\EditableFieldWords;

/**
 * The fields a course's form offers to let its instructors edit, and the names its page says them by
 * (docs/design.md EVT-1, MEM-13): the built-in ones and the organization's own fields in use, which
 * listProfileFields answers, each with whether the signed-in person may add it, holding the permission
 * that sets it for everyone ({@see EditableFieldWords::permission()}). Nothing is kept: each form asks
 * again.
 */
final readonly class EditableFieldChoices
{
    /** The most of the organization's fields read: the largest page the API gives. */
    private const int MOST = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  CurrentPerson  $access  Whether the person holds each field's permission.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
    ) {}

    /**
     * What the form offers: every field by token with its name, whether the person may add each, and the
     * refusal of the organization's fields, whose choices are then left out.
     *
     * @return array{choices: array<string, string>, allowed: array<string, bool>, refusal: ?ShownRefusal}
     */
    public function offered(): array
    {
        $fields = $this->api->listProfileFields(null, self::MOST);
        $refusal = $fields instanceof Refusal ? $this->refusals->forPerson($fields, 'listProfileFields') : null;
        $choices = EditableFieldWords::choices($fields instanceof Refusal ? [] : $fields->items);
        $allowed = [];
        foreach (array_keys($choices) as $token) {
            $allowed[$token] = $this->access->holds(EditableFieldWords::permission($token));
        }

        return ['choices' => $choices, 'allowed' => $allowed, 'refusal' => $refusal];
    }

    /**
     * The names of a course's list, joined, or "None": the organization's fields are read only where the
     * list names one.
     *
     * @param  list<EditableField>  $items  The course's list.
     */
    public function listed(array $items): string
    {
        if (! EditableFieldWords::namesProfileField($items)) {
            return EditableFieldWords::listed($items, EditableFieldWords::choices([]));
        }
        $fields = $this->api->listProfileFields(null, self::MOST);

        return EditableFieldWords::listed($items, EditableFieldWords::choices($fields instanceof Refusal ? [] : $fields->items));
    }
}
