<?php

declare(strict_types=1);

namespace App\Services\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\EditableField;
use App\ApiClient\PendingCall;
use App\ApiClient\ProfileFieldList;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\EditableFieldWords;

/**
 * The fields a program's form offers to let its instructors edit, and the names its page says them by
 * (EVT-1, MEM-13): the built-in ones and the organization's own fields in use, which
 * listProfileFields answers, each with whether the signed-in person may add it, as they may make the call
 * that sets it for everyone, or hold the permission it is set under ({@see EditableFieldWords::asked()}).
 * Nothing is kept: each form asks again.
 */
final readonly class EditableFieldChoices
{
    /** The most of the organization's fields read: the largest page the API gives. */
    private const int MOST = 100;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  CurrentPerson  $access  Whether the person may make each field's call.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
    ) {}

    /**
     * What the form offers: every field by token with its name, whether the person may add each, and the
     * refusal of the organization's fields, whose choices are then left out.
     *
     * @param  ?PendingCall<ProfileFieldList>  $asked  The fields, asked ({@see ask()}); null to read them here.
     * @return array{choices: array<string, string>, allowed: array<string, bool>, refusal: ?ShownRefusal}
     */
    public function offered(?PendingCall $asked = null): array
    {
        $fields = ($asked ?? $this->ask())->answer();
        $refusal = $fields instanceof Refusal ? $this->refusals->forPerson($fields, 'listProfileFields') : null;
        $choices = EditableFieldWords::choices($fields instanceof Refusal ? [] : $fields->items);
        $allowed = [];
        foreach (array_keys($choices) as $token) {
            $allowed[$token] = $this->access->allows(EditableFieldWords::asked($token));
        }

        return ['choices' => $choices, 'allowed' => $allowed, 'refusal' => $refusal];
    }

    /**
     * The organization's fields, added to the request's pool, as {@see offered()} reads them.
     *
     * @return PendingCall<ProfileFieldList>
     */
    public function ask(): PendingCall
    {
        return $this->pool->listProfileFields(null, self::MOST);
    }

    /**
     * The names of a program's list, joined, or "None": the organization's fields are read only where the
     * list names one.
     *
     * @param  list<EditableField>  $items  The program's list.
     */
    public function listed(array $items): string
    {
        if (! EditableFieldWords::namesProfileField($items)) {
            return EditableFieldWords::listed($items, EditableFieldWords::choices([]));
        }
        $fields = $this->pool->listProfileFields(null, self::MOST)->answer();

        return EditableFieldWords::listed($items, EditableFieldWords::choices($fields instanceof Refusal ? [] : $fields->items));
    }
}
