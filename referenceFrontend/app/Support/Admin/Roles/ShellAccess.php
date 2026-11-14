<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;

/**
 * Who has a shell on the server, as the report of who may do what shows it (docs/design.md PRM-8, R132):
 * every person who holds the global admin permission now, each with a tick where the setting
 * `shellAccessPersonIds`, an object keyed by person id, names them, and apart, the people it names who
 * hold it no longer, to be taken off once their shell is gone. Nothing here is worked out beyond putting the two answers side by
 * side: the list is the setting, and who holds the permission is the API's answer.
 */
final readonly class ShellAccess
{
    /** The setting that lists who has a shell. */
    public const string SETTING = 'shellAccessPersonIds';

    /** The form's field: the ids ticked. */
    public const string FIELD = 'shellAccess';

    /** The form's field of the ids the setting named when the form was drawn, so that only a changed tick is sent. */
    public const string LISTED_FIELD = 'shellAccessListed';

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
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $listed  The setting's value: an object of person id to true.
     */
    public static function of(array $holders, string|int|float|bool|array|\stdClass|null $listed): self
    {
        $ids = [];
        if ($listed instanceof \stdClass) {
            foreach (get_object_vars($listed) as $id => $on) {
                if ($on === true) {
                    $ids[] = (string) $id;
                }
            }
        }
        $admins = [];
        foreach ($holders as $holder) {
            $admins[$holder->person->id] = ['id' => $holder->person->id, 'name' => $holder->person->name, 'listed' => in_array($holder->person->id, $ids, true)];
        }

        return new self(array_values($admins), array_values(array_diff($ids, array_map('strval', array_keys($admins)))));
    }

    /**
     * Every id the setting names: the system admins ticked, then those apart.
     *
     * @return list<string>
     */
    public function listed(): array
    {
        $ticked = array_filter($this->admins, static fn (array $admin): bool => $admin['listed']);

        return [...array_map(static fn (array $admin): string => $admin['id'], array_values($ticked)), ...$this->apart];
    }

    /**
     * The change the form asks for, as a patch of the setting: each person ticked who was not listed is
     * added (true) and each listed who is unticked is taken off (null), and nobody else is named, so a
     * save never puts back what another admin changed meanwhile (R244).
     *
     * @param  list<string>  $ticked  The ids ticked.
     * @param  list<string>  $listed  The ids the setting named when the form was drawn.
     */
    public static function patch(array $ticked, array $listed): \stdClass
    {
        $patch = new \stdClass;
        foreach (array_diff($ticked, $listed) as $id) {
            $patch->{$id} = true;
        }
        foreach (array_diff($listed, $ticked) as $id) {
            $patch->{$id} = null;
        }

        return $patch;
    }
}
