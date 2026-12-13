<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\PermissionHolder;

/**
 * Who has a shell on the server, as the report of who may do what shows it (docs/design.md PRM-8, R132):
 * every person who holds the global admin permission now, each with a tick where the setting
 * `shellAccessPersonIds`, an object keyed by person id, names them, and apart, the people it names who are
 * not among those holders. Of those, the ones the API says hold the permission no longer are to be taken
 * off once their shell is gone; the rest are people the API does not show this viewer (R129), who may
 * still be system admins, so the page says to check the role before taking anyone off. Nothing here is
 * worked out beyond putting the answers side by side: the list is the setting, who holds the permission
 * is the API's answer, and whether one person holds it no longer is that person's own answer. The
 * setting's version tag, as it was read, goes with the list, for the form that saves it
 * (App\Support\Admin\RecordTags).
 */
final readonly class ShellAccess
{
    /** The setting that lists who has a shell. */
    public const string SETTING = 'shellAccessPersonIds';

    /** The form's field: the ids ticked. */
    public const string FIELD = 'shellAccess';

    /** The form's field of the ids the setting named when the form was drawn, so that only a changed tick is sent. */
    public const string LISTED_FIELD = 'shellAccessListed';

    /** The words on the pill of a person listed who holds the global admin permission no longer. */
    public const string NO_LONGER = 'No longer a system admin';

    /** The words on the pill of a person listed whom the viewer may not see. */
    public const string UNSEEN = 'Not shown to you';

    /**
     * @param  list<array{id: string, name: string, listed: bool}>  $admins  Each system admin now, and whether the list names them.
     * @param  list<string>  $noLonger  The ids on the list of people the API says hold the global admin permission no longer.
     * @param  list<string>  $unseen  The ids on the list of people who are not among the holders shown to this viewer, and whom the API did not say hold it no longer.
     * @param  string  $etag  The setting's version tag, as it was read.
     */
    public function __construct(
        public array $admins,
        public array $noLonger,
        public array $unseen,
        public string $etag,
    ) {}

    /**
     * The ids the setting names.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $listed  The setting's value: an object of person id to true.
     * @return list<string>
     */
    public static function listedIds(string|int|float|bool|array|\stdClass|null $listed): array
    {
        $ids = [];
        if ($listed instanceof \stdClass) {
            foreach (get_object_vars($listed) as $id => $on) {
                if ($on === true) {
                    $ids[] = (string) $id;
                }
            }
        }

        return $ids;
    }

    /**
     * The ids the setting names that are not among the holders.
     *
     * @param  list<PermissionHolder>  $holders  Who holds the global admin permission now, as shown to the viewer.
     * @param  list<string>  $listedIds  The ids the setting names.
     * @return list<string>
     */
    public static function apart(array $holders, array $listedIds): array
    {
        return array_values(array_diff($listedIds, array_map(static fn (PermissionHolder $holder): string => $holder->person->id, $holders)));
    }

    /**
     * The answers side by side.
     *
     * @param  list<PermissionHolder>  $holders  Who holds the global admin permission now, every page of it.
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $listed  The setting's value: an object of person id to true.
     * @param  list<string>  $noLonger  Those apart whom the API answered as holding it no longer.
     * @param  string  $etag  The setting's version tag, as it was read.
     */
    public static function of(array $holders, string|int|float|bool|array|\stdClass|null $listed, array $noLonger, string $etag): self
    {
        $ids = self::listedIds($listed);
        $admins = [];
        foreach ($holders as $holder) {
            $admins[$holder->person->id] = ['id' => $holder->person->id, 'name' => $holder->person->name, 'listed' => in_array($holder->person->id, $ids, true)];
        }
        $apart = self::apart($holders, $ids);

        return new self(array_values($admins), array_values(array_intersect($apart, $noLonger)), array_values(array_diff($apart, $noLonger)), $etag);
    }

    /**
     * Every id the setting names: the system admins ticked, then those apart.
     *
     * @return list<string>
     */
    public function listed(): array
    {
        $ticked = array_filter($this->admins, static fn (array $admin): bool => $admin['listed']);

        return [...array_map(static fn (array $admin): string => $admin['id'], array_values($ticked)), ...$this->noLonger, ...$this->unseen];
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

    /**
     * Every person the setting names, as the line of pills draws them: the system admins listed by name, then
     * each listed who holds the global admin permission no longer, by id and marked so, then each the viewer may
     * not see, marked so.
     *
     * @return list<array{id: string, name: string, type?: string}>
     */
    public function chosen(): array
    {
        $chosen = [];
        foreach ($this->admins as $admin) {
            if ($admin['listed']) {
                $chosen[] = ['id' => $admin['id'], 'name' => $admin['name']];
            }
        }
        foreach ($this->noLonger as $personId) {
            $chosen[] = ['id' => $personId, 'name' => $personId, 'type' => self::NO_LONGER];
        }
        foreach ($this->unseen as $personId) {
            $chosen[] = ['id' => $personId, 'name' => 'A person you may not see, id '.$personId, 'type' => self::UNSEEN];
        }

        return $chosen;
    }
}
