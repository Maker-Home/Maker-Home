<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Services\Requirements\Requirements;
use App\Services\Requirements\RequirementsMet;
use App\Support\Requirements\RequirementToSet;

/**
 * What a person must have before a certification is granted to them (docs/design.md CERT-15): the one place a
 * certification's list of requirements is written, and judged for a person by {@see RequirementsMet}. The list is
 * sent whole and replaces the certification's own; a certification starts with none, and a deleted one keeps its
 * list. Each row goes through the audit path, as a change of the certification it belongs to. An agreement a
 * certification not deleted requires is not retired and keeps its signing ({@see Requirements::firstRequiring()}).
 */
final readonly class CertificationRequirements
{
    /**
     * @param  RequirementsMet  $met  Whether a person meets each requirement.
     */
    public function __construct(private RequirementsMet $met) {}

    /**
     * Write a certification's list whole, in the order given, inside the caller's transaction and under the
     * certification's row lock, which the caller holds: each row kept at its new place, each one not given
     * removed, and each new one added, every row through the audit path. A row that does not change is not
     * written, so a list the same as the stored one writes nothing. A row is the same requirement while its
     * type, and for an agreement its document, are the same; a credential's choice changes in its row.
     *
     * @param  Certification  $certification  The certification, saved and locked.
     * @param  list<RequirementToSet>  $requirements  The list, as {@see Requirements::checked()} answered it.
     */
    public function set(Certification $certification, array $requirements): void
    {
        $wanted = [];
        foreach ($requirements as $index => $requirement) {
            $wanted[self::identity($requirement->type->value, $requirement->document?->id)] = [$index + 1, $requirement];
        }
        /** @var list<Requirement> $rows */
        $rows = array_values(Requirement::query()->where('certification_id', $certification->id)->orderBy('id')->lockForUpdate()->get()->all());
        $kept = [];
        foreach ($rows as $row) {
            if (! isset($wanted[self::identity($row->type->value, $row->document_id)])) {
                $row->delete();

                continue;
            }
            $kept[] = $row;
        }
        foreach ($kept as $row) {
            $identity = self::identity($row->type->value, $row->document_id);
            [$position, $requirement] = $wanted[$identity];
            $row->position = $position;
            $row->accepts = $requirement->accepts;
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$identity]);
        }
        foreach ($wanted as [$position, $requirement]) {
            (new Requirement([
                'certification_id' => $certification->id,
                'position' => $position,
                'type' => $requirement->type,
                'document_id' => $requirement->document?->id,
                'accepts' => $requirement->accepts,
            ]))->save();
        }
    }

    /**
     * Each certification's requirements, in its order, in one statement however many.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Requirement>> By the certification's row key; a certification that has none is left out.
     */
    public function of(array $certificationKeys): array
    {
        if ($certificationKeys === []) {
            return [];
        }
        $lists = [];
        foreach (Requirement::query()->whereIn('certification_id', array_values(array_unique($certificationKeys)))->orderBy('certification_id')->orderBy('position')->get() as $requirement) {
            $lists[(int) $requirement->certification_id][] = $requirement;
        }

        return $lists;
    }

    /**
     * Whether one person meets each requirement of some lists already read, at a moment, as
     * {@see RequirementsMet} answers it: a fixed number of statements however many lists.
     *
     * @param  array<int, list<Requirement>>  $lists  Each list, by its holder's row key.
     * @param  Person  $person  The person, a whole record.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the requirement's row key.
     */
    public function metOf(array $lists, Person $person, \DateTimeImmutable $at): array
    {
        return $lists === [] ? [] : $this->met->ofEach(array_merge(...array_values($lists)), [$person], $at)[$person->id] ?? [];
    }

    /**
     * Of some people and some certifications, each requirement each person does not meet at a moment, as
     * {@see RequirementsMet} answers it for the certifications' lists: a fixed number of statements however many
     * people and certifications. Each person is judged as their whole record stands, their date of birth
     * included: one loaded with only a few columns is read again whole, never judged an adult for want of it.
     *
     * @param  list<Person>  $people  The people, whole records where they can be.
     * @param  list<Certification>  $certifications  The certifications.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array<int, list<Requirement>>> By the person's row key, then the certification's, in the
     *                                                   list's order; a person who meets every one, and a
     *                                                   certification they meet, is left out.
     */
    public function unmet(array $people, array $certifications, \DateTimeImmutable $at): array
    {
        $lists = $people === [] ? [] : $this->of(array_map(static fn (Certification $certification): int => $certification->id, $certifications));
        if ($lists === []) {
            return [];
        }
        $met = $this->met->ofEach(array_merge(...array_values($lists)), $people, $at);
        $unmet = [];
        foreach ($people as $person) {
            foreach ($lists as $certificationKey => $requirements) {
                foreach ($requirements as $requirement) {
                    if (! ($met[$person->id][$requirement->id] ?? false)) {
                        $unmet[$person->id][$certificationKey][] = $requirement;
                    }
                }
            }
        }

        return $unmet;
    }

    /**
     * What makes a row the same requirement: its type, and for an agreement its document.
     *
     * @param  string  $type  Its type's value.
     * @param  ?int  $documentKey  The agreement's row key; null for any other type.
     */
    private static function identity(string $type, ?int $documentKey): string
    {
        return $type.':'.($documentKey ?? '');
    }
}
