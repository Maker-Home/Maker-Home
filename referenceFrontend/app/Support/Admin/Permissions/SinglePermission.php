<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * One permission as the catalogue of permissions gives it (`x-catalogues.permissions`, docs/design.md
 * PRM-1): its key, the words a screen shows for it, its one short sentence where it has one, whether it reads personal data, and the types of record a holding of it can be limited to. A
 * single permission is the one value a role, a certification or a key holds: every tick box a screen
 * sends carries a key and is labelled by that key's words. The catalogue's longer description of it
 * (its `meaning`) is no part of a screen's grid, so it is not kept here.
 */
final readonly class SinglePermission
{
    /**
     * @param  string  $key  The key, as `members.person.view`.
     * @param  string  $area  The area it is in.
     * @param  string  $words  The words a screen shows for it.
     * @param  ?string  $sentence  Its one short sentence; null where it has none.
     * @param  bool  $readsPersonalData  Whether it reads a person's details.
     * @param  list<string>  $mayBeLimitedTo  The types of record a holding of it can be limited to, as the catalogue names them.
     */
    public function __construct(
        public string $key,
        public string $area,
        public string $words,
        public ?string $sentence,
        public bool $readsPersonalData,
        public array $mayBeLimitedTo,
    ) {}

    /**
     * Whether a holding limited to one record of a type gives it: a certification within an area gives
     * only what can be limited to an area.
     *
     * @param  string  $type  The type of record, as the catalogue names it (`area`, `course`, `mailingList`).
     */
    public function mayBeLimitedTo(string $type): bool
    {
        return in_array($type, $this->mayBeLimitedTo, true);
    }
}
