<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\WorkingTable;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;

/**
 * The agreements part's references to people, for a merge (docs/design.md MEM-14): each signature names
 * the person it is for and the guardian who signed, and both move to the person kept. A signature is
 * evidence and is never removed, so a merge refuses nothing and removes nothing.
 *
 * Before they move, each signature typed while registering by the record whose sign-in is not kept, for
 * itself or as a guardian, is voided (D214): it was typed before anyone proved that the address was the
 * typist's, so it never counts as the kept record's own, and stays on record as not counted. Where
 * neither record had a sign-in, neither is the one whose sign-in is lost, and nothing is voided.
 *
 * Each claim that a person was told to sign an agreement again moves too (AGR-3), and one that says what
 * a claim of the person kept says already is dropped, so the kept person is not told twice. Until the
 * claims' table is there, there is none to move.
 */
final readonly class AgreementReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  WorkingStore  $store  The claims of who was told to sign again.
     * @param  AgreementAnnouncementsTable  $announcements  Whether the claims' table is there yet.
     */
    public function __construct(
        private WorkingStore $store,
        private AgreementAnnouncementsTable $announcements,
    ) {}

    /**
     * Nothing of agreements stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person each signature is for, and its guardian, and each claim of who was told to sign
     * again, to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $lost = $merge->keepSignInOf === null ? null : ($merge->keepSignInOf->id === $merge->from->id ? $merge->to : $merge->from);
        if ($lost !== null) {
            $this->voidTypedWhileRegistering($lost);
        }
        foreach (AgreementSignature::personColumns() as $column) {
            foreach (AgreementSignature::query()->where($column, $merge->from->id)->orderBy('id')->get() as $signature) {
                $signature->movePersonReference($column, $merge);
            }
        }
        if ($this->announcements->isThere()) {
            $this->store->statement(
                WorkingTable::AgreementAnnouncements,
                'DELETE FROM agreement_announcements merged WHERE merged.person_id = ? AND EXISTS (SELECT 1 FROM agreement_announcements kept WHERE kept.person_id = ? AND kept.agreement_id = merged.agreement_id AND kept.sign_again_by = merged.sign_again_by AND kept.moment = merged.moment)',
                [$merge->from->id, $merge->to->id],
            );
            $this->store->statement(WorkingTable::AgreementAnnouncements, 'UPDATE agreement_announcements SET person_id = ? WHERE person_id = ?', [$merge->to->id, $merge->from->id]);
        }
    }

    /**
     * Void each signature a record typed while registering, for itself or as a guardian, that is not
     * void already.
     *
     * @param  Person  $person  The record whose sign-in the merge does not keep.
     */
    private function voidTypedWhileRegistering(Person $person): void
    {
        $typed = AgreementSignature::query()->where('place', AgreementSigningPlace::Registering->value)
            ->where(static function (Builder $signed) use ($person): void {
                $signed->where(static function (Builder $own) use ($person): void {
                    $own->where('person_id', $person->id)->whereNull('guardian_person_id');
                })->orWhere('guardian_person_id', $person->id);
            })
            ->whereNotIn('id', AgreementSignatureVoid::query()->select('agreement_signature_id'))
            ->orderBy('id')->get();
        foreach ($typed as $signature) {
            (new AgreementSignatureVoid(['agreement_signature_id' => $signature->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save();
        }
    }
}
