<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\SettingType;
use App\Support\PublicId;
use App\Support\SettingDeclaration;
use Closure;

/**
 * Who may have a shell on the server (docs/design.md PRM-8, OPS-31): a structured setting a system admin
 * keeps by hand, a list of person ids, starting empty, read by the report of who may do what beside the
 * holders of the system admin role. It is a setting and not a mark on a holding, because a mark would go
 * with the role, and the moment a role ends is the moment the list matters most: a person on it who no
 * longer holds the role is shown apart, to be taken off once their shell is gone. The server grants and
 * checks nothing by it; the shell is the host's.
 */
final readonly class ShellAccessSettings
{
    /** The ids of the people who may have a shell on the server. */
    public const string PERSON_IDS = 'shellAccessPersonIds';

    /**
     * The declaration.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::PERSON_IDS, SettingType::Structured, [])];
    }

    /**
     * The check of the list: a list of person ids, each in the form a person's id takes, each once.
     *
     * @return Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function personIdsCheck(): Closure
    {
        return static function (string|int|bool|array $value): ?string {
            if (! is_array($value) || ! array_is_list($value)) {
                return 'This setting is a list of person ids.';
            }
            foreach ($value as $id) {
                if (! is_string($id) || ! PublicId::fromText($id) instanceof PublicId) {
                    return 'Each entry is a person\'s id, 22 letters and digits.';
                }
            }
            if (count(array_unique($value)) !== count($value)) {
                return 'Each person is on the list once.';
            }

            return null;
        };
    }
}
