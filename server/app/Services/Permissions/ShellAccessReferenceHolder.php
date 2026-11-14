<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SettingsReader;
use App\Services\Settings\SettingsStore;
use App\Support\People\PersonMerge;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\Refusal;

/**
 * The list of who may have a shell on the server, for a merge (docs/design.md MEM-14, R73, OPS-31,
 * R132): it is keyed by person id, so a person on it who is merged into another record would be left
 * under an id that names nobody, and the person kept shown as not on it, though they still have the
 * shell. A merged person on the list is taken off it and the person kept put on, in place and in the
 * merge's transaction, through the settings' one path ({@see SettingsStore::patch()}), so another
 * admin's change to the list meanwhile stands. Where the merged person is not on it nothing is written.
 */
final readonly class ShellAccessReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SettingsStore  $store  Changes the list in place.
     * @param  SettingsReader  $settings  The list, for a stored value that is kept encrypted.
     */
    public function __construct(private SettingsStore $store, private SettingsReader $settings) {}

    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Put the person kept on the list in place of the person merged, where the merged person is on it.
     *
     * @param  PersonMerge  $merge  The merge.
     *
     * @throws \LogicException When the setting is not declared, or the list refuses an id a person on
     *                         file has, which its check never does.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $declaration = $this->store->declared(ShellAccessSettings::PERSON_IDS)
            ?? throw new \LogicException('The setting of who may have a shell is declared by the permissions part.');
        $view = $this->store->view($declaration);
        $listed = $view->secret ? $this->settings->structured(ShellAccessSettings::PERSON_IDS) : (array) $view->value;
        if (! array_key_exists($merge->from->public_id, $listed)) {
            return;
        }
        $patched = $this->store->patch($declaration, (object) [$merge->from->public_id => null, $merge->to->public_id => true]);
        if ($patched instanceof Refusal) {
            throw new \LogicException("The list of who may have a shell did not take the person kept: {$patched->devMessage}");
        }
    }
}
