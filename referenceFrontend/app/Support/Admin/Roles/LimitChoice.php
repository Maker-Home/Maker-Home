<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\HoldingLimitType;
use App\ApiClient\RefusalCode;
use App\ApiClient\RoleGrantLimit;
use App\ApiClient\RoleGrantLimitInput;
use App\Support\Api\ShownRefusal;
use App\Support\Ids;

/**
 * What a holding of a role is limited to, as the forms that give and change one send it (docs/design.md
 * PRM-5): one choice of a list that holds the areas, the programs and the mailing lists, sent as the type and
 * the id with a colon between (`area:…`, `program:…`, `mailingList:…`), and nothing for Everything. Which
 * limit a role can take is the server's to answer: a choice of a type the role cannot take is sent, and the
 * server's refusal is drawn beside the field.
 */
final class LimitChoice
{
    /** The form's field of the choice. */
    public const string FIELD = 'limit';

    /** The change form's field of the choice it was drawn with, so a choice left as it was is not sent. */
    public const string SHOWN = 'limitShown';

    /** The fields a refusal of the limit names, the server's and this form's: the field of the choice is at fault for each. */
    public const array FAULTS = [self::FIELD, self::FIELD.'.type', self::FIELD.'.recordId'];

    /**
     * The value of a choice in the form: empty for Everything.
     *
     * @param  ?RoleGrantLimit  $limit  The limit; null for none.
     */
    public static function valueOf(?RoleGrantLimit $limit): string
    {
        if ($limit === null) {
            return '';
        }

        return self::value($limit->type instanceof HoldingLimitType ? $limit->type->value : $limit->type, $limit->recordId);
    }

    /**
     * The value of one record's choice in the form.
     *
     * @param  HoldingLimitType|string  $type  The type of record, or a type the frontend does not know, as the API wrote it.
     * @param  string  $id  The record's id.
     */
    public static function value(HoldingLimitType|string $type, string $id): string
    {
        return ($type instanceof HoldingLimitType ? $type->value : $type).':'.$id;
    }

    /**
     * The limit a form that gives a role sent ({@see read()}), where a field not sent, or not sent as text, is
     * the fault of a value that is not a choice and never Everything: only the form's own Everything, sent
     * empty, is no limit.
     *
     * @param  ?string  $sent  What the form sent; null where it sent no text.
     */
    public static function readSent(?string $sent): RoleGrantLimitInput|ShownRefusal|null
    {
        return $sent === null ? self::fault() : self::read($sent);
    }

    /**
     * The limit a form sent: null for Everything, or the fault, before the API is asked, of a value that is
     * not a type of record and an id.
     *
     * @param  string  $sent  What the form sent.
     */
    public static function read(string $sent): RoleGrantLimitInput|ShownRefusal|null
    {
        if ($sent === '') {
            return null;
        }
        [$type, $id] = array_pad(explode(':', $sent, 2), 2, '');
        $known = HoldingLimitType::tryFrom($type);
        if ($known === null || preg_match(Ids::REGEX, $id) !== 1) {
            return self::fault();
        }

        return new RoleGrantLimitInput($known, $id);
    }

    /**
     * The fault of a value that is not one of the choices, beside the field.
     */
    private static function fault(): ShownRefusal
    {
        return new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved: choose what the role is limited to from the list.', [self::FIELD => 'Choose one of the choices.']);
    }
}
