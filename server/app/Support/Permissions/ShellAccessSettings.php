<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\SettingType;
use App\Support\PublicId;
use App\Support\SettingDeclaration;
use Closure;

/**
 * Who may have a shell on the server (docs/design.md PRM-8, OPS-31, R244): a structured setting a system
 * admin keeps by hand, an object keyed by person id, each with the value true, starting empty, read by
 * the report of who may do what beside the holders of the system admin role. It is changed in place with
 * changeSetting, a person added by setting their id to true and taken off by setting it to null, so an
 * admin's change never puts back a list another admin changed meanwhile; it is never read, changed and
 * written back whole. It is a setting and not a mark on a holding, because a mark would go with the role,
 * and the moment a role ends is the moment the list matters most: a person on it who no longer holds the
 * role is shown apart, to be taken off once their shell is gone. The server grants and checks nothing by
 * it; the shell is the host's.
 */
final readonly class ShellAccessSettings
{
    /** The people who may have a shell on the server, by person id. */
    public const string PERSON_IDS = 'shellAccessPersonIds';

    /**
     * The declaration.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::PERSON_IDS, SettingType::Structured, [], keyed: true)];
    }

    /**
     * The check of the setting: an object keyed by person id, each key the id of a person who stands, and
     * each value true; empty where nobody is on it. An id typed wrong, and the id of a record merged into
     * another, which leads to the person kept and names nobody on the list (MEM-14, R73), are refused,
     * saying which; one stored before is still taken off by setting it to null, since the check reads the
     * value as it would be stored.
     *
     * @param  Closure(string): bool  $stands  Whether a person's id names a person who stands and was not
     *                                         merged into another, as the people part answers it.
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function personIdsCheck(Closure $stands): Closure
    {
        return static function (string|int|bool|array $value) use ($stands): ?string {
            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                return 'This setting is an object keyed by person id, each with the value true.';
            }
            foreach ($value as $id => $on) {
                if (! is_string($id) || ! PublicId::fromText($id) instanceof PublicId) {
                    return 'Each key is a person\'s id, '.PublicId::LENGTH.' letters and digits.';
                }
                if ($on !== true) {
                    return 'Each person on it has the value true; a person is taken off by setting their id to null.';
                }
            }
            foreach (array_keys($value) as $id) {
                if (! $stands((string) $id)) {
                    return "{$id} is not the id of a person on record: it is typed wrong, or is a record merged into another, whose id leads to the person kept.";
                }
            }

            return null;
        };
    }
}
