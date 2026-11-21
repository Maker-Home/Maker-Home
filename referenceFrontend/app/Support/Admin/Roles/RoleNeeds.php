<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\CertificationList;
use App\ApiClient\NeededCertification;
use App\ApiClient\Omitted;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The certifications a role needs, as the role's form draws and sends them (docs/design.md PRM-7): one
 * tick for each certification in use, and a mark that the ticks were drawn, so a form drawn without them
 * (where the certifications could not be read) leaves what the role needs as it stands. The words the
 * role's page says of them: "Needs: Laser cutter, Wood shop." or "Needs: nothing.".
 */
final class RoleNeeds
{
    /** The form's field that holds the certifications the role needs, ticked. */
    public const string FIELD = 'needsCertifications';

    /** The form's field that says the ticks were drawn, so that none ticked means the role needs nothing. */
    public const string DRAWN = 'needsDrawn';

    /** How many certifications the form reads to offer: the largest page the API gives. */
    public const int READ = 200;

    /**
     * What the form sent: the ids ticked, each once, or Omitted where the ticks were not drawn.
     *
     * @param  Request  $request  The form.
     * @return list<string>|Omitted
     */
    public static function sent(Request $request): array|Omitted
    {
        if (FormInput::sent($request, self::DRAWN) === null) {
            return Omitted::Field;
        }

        return array_values(array_unique(FormInput::values($request, self::FIELD)));
    }

    /**
     * What a refusal says is wrong with what the role needs: the words of its first field that names it,
     * the whole list or one of its entries (`needsCertifications.{i}`); null where it names none.
     *
     * @param  ?ShownRefusal  $refused  The refusal the form is drawn with; null for none.
     */
    public static function fault(?ShownRefusal $refused): ?string
    {
        foreach ($refused === null ? [] : $refused->fields as $field => $words) {
            if ($field === self::FIELD || str_starts_with($field, self::FIELD.'.')) {
                return $words;
            }
        }

        return null;
    }

    /**
     * The certifications the form offers, by id: those in use as the API lists them, then any the role
     * needs now that the list did not give, so a save never drops one the form could not draw.
     *
     * @param  ?CertificationList  $certifications  The API's list; null to offer only what the role needs now.
     * @param  list<NeededCertification>  $needed  What the role needs now; empty for a new role.
     * @return array<string, string> Each certification's name, by its id.
     */
    public static function choices(?CertificationList $certifications, array $needed = []): array
    {
        $choices = [];
        foreach ($certifications === null ? [] : $certifications->items as $certification) {
            if ($certification->retiredAt === null) {
                $choices[$certification->id] = $certification->name;
            }
        }
        foreach ($needed as $one) {
            $choices[$one->certificationId] ??= $one->name;
        }

        return $choices;
    }

    /**
     * The role page's line: "Needs: {certifications}." or "Needs: nothing.".
     *
     * @param  list<NeededCertification>  $needed  What the role needs, as the API answers it.
     */
    public static function line(array $needed): string
    {
        if ($needed === []) {
            return 'Needs: nothing.';
        }

        return 'Needs: '.implode(', ', array_map(static fn (NeededCertification $one): string => $one->name, $needed)).'.';
    }

    /**
     * The review's line of who would stop: "{n} holders would stop now: {names}."; null where nobody would.
     *
     * @param  list<string>  $names  The names the preview gives.
     */
    public static function stopping(array $names): ?string
    {
        if ($names === []) {
            return null;
        }

        return count($names).' '.(count($names) === 1 ? 'holder' : 'holders').' would stop now: '.implode(', ', $names).'.';
    }
}
