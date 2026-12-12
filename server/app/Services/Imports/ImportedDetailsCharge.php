<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\People\ContactDetailsOwnership;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether an import source is still in charge of a person's details (docs/design.md MIG-25, INT-15): while
 * the person is linked from a source that is on, by a link that has not ended, and has set no password
 * here. A source switched off is in charge of nobody. A
 * person who has set a password signs in here and is in charge of their own details, and the import
 * leaves them, so this answers what the import does. A sign-in address alone does not: the import gives
 * one to each person it brings (D286).
 *
 * When a source last brought the person is derived from its runs (MIG-29), as {@see ImportedRecordsBrought}
 * answers it: the latest end of a finished run that wrote, of the whole source or for this person, and
 * never a whole run that listed the person's records as gone or not placed. Runs are purged after a
 * time, so a person no run has read since reads as never brought.
 */
final readonly class ImportedDetailsCharge implements ContactDetailsOwnership
{
    /**
     * @param  Passwords  $passwords  Whether a person has chosen a password here: a temporary one an admin set does not count (SEC-69).
     * @param  ImportedRecordsBrought  $brought  When a source last brought a record.
     * @param  ImportLinkColumns  $columns  Whether a link's end can be read yet.
     */
    public function __construct(private Passwords $passwords, private ImportedRecordsBrought $brought, private ImportLinkColumns $columns) {}

    /**
     * Whether an import source is in charge of the person's details.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isManagedExternally(Person $person): bool
    {
        return ! $this->passwords->hasChosen($person) && $this->links($person)->exists();
    }

    /**
     * When a source in charge of the person last brought them.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getLastImportedAt(Person $person): ?\DateTimeImmutable
    {
        if (! $this->isManagedExternally($person)) {
            return null;
        }
        $links = $this->links($person)->get();

        return $this->brought->at(
            array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->plugin_id, $links->all()))),
            ImportType::People->value,
            array_values(array_map(static fn (ImportLink $link): string => $link->source_reference, $links->all())),
            [$person->id],
        );
    }

    /**
     * Of some people, those a source is in charge of, each with when a source in charge of them last
     * brought them, as {@see isManagedExternally()} and {@see getLastImportedAt()} answer for one: whether each
     * has a password, their links and when the links' sources last brought them, each read once for all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?\DateTimeImmutable> By the row keys of those a source is in charge of.
     */
    #[\Override]
    public function getManagedExternallyByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $withPassword = $this->passwords->choosersAmong($keys);
        $keys = array_values(array_filter($keys, static fn (int $key): bool => ! isset($withPassword[$key])));
        if ($keys === []) {
            return [];
        }
        /** @var array<int, list<ImportLink>> $links */
        $links = [];
        foreach ($this->linksOf($keys)->orderBy('id')->get() as $link) {
            $links[(int) $link->person_id][] = $link;
        }
        $asked = [];
        foreach ($links as $personKey => $ofPerson) {
            $asked[] = [
                'pluginIds' => array_values(array_unique(array_map(static fn (ImportLink $link): int => $link->plugin_id, $ofPerson))),
                'type' => ImportType::People->value,
                'references' => array_map(static fn (ImportLink $link): string => $link->source_reference, $ofPerson),
                'personIds' => [$personKey],
            ];
        }
        $at = $asked === [] ? [] : $this->brought->atEach($asked);
        $charged = [];
        foreach (array_keys($links) as $position => $personKey) {
            $charged[$personKey] = $at[$position] ?? null;
        }

        return $charged;
    }

    /**
     * The person's links from a source that is on.
     *
     * @param  Person  $person  The person.
     * @return Builder<ImportLink>
     */
    private function links(Person $person): Builder
    {
        return $this->linksOf([$person->id]);
    }

    /**
     * Some people's links from a source that is on.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return Builder<ImportLink>
     */
    private function linksOf(array $personKeys): Builder
    {
        return $this->columns->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->whereIn('person_id', $personKeys)
            ->whereIn('plugin_id', PluginRecord::query()->select('id')->where('state', PluginState::InUse->value));
    }
}
