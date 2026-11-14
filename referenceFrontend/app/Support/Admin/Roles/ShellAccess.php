<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;

/**
 * Who has a shell on the server, as the report of who may do what shows it (docs/design.md PRM-8, R132):
 * every person who holds the global admin permission now, each with a tick where the setting
 * `shellAccessPersonIds` lists them, and apart, the people the list names who hold it no longer, to be
 * taken off once their shell is gone. Nothing here is worked out beyond putting the two answers side by
 * side: the list is the setting, and who holds the permission is the API's answer.
 */
final readonly class ShellAccess
{
    /** The setting that lists who has a shell. */
    public const string SETTING = 'shellAccessPersonIds';

    /** The form's field: the ids ticked, sent whole as the setting's new value. */
    public const string FIELD = 'shellAccess';

    /**
     * @param  list<array{id: string, name: string, listed: bool}>  $admins  Each system admin now, and whether the list names them.
     * @param  list<string>  $apart  The ids on the list of people who are not a system admin now.
     */
    public function __construct(
        public array $admins,
        public array $apart,
    ) {}

    /**
     * The two answers side by side.
     *
     * @param  list<PermissionHolder>  $holders  Who holds the global admin permission now.
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $listed  The setting's value: a list of ids, or none set.
     */
    public static function of(array $holders, string|int|float|bool|array|\stdClass|null $listed): self
    {
        $ids = is_array($listed) ? array_values(array_filter($listed, is_string(...))) : [];
        $admins = [];
        foreach ($holders as $holder) {
            $admins[$holder->person->id] = ['id' => $holder->person->id, 'name' => $holder->person->name, 'listed' => in_array($holder->person->id, $ids, true)];
        }

        return new self(array_values($admins), array_values(array_diff($ids, array_keys($admins))));
    }
}
