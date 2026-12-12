<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Database\ConnectionInterface;

/**
 * Agreements signed for tests (docs/design.md AGR-3, AGR-4, AGR-8, ACC-30): an agreement of a test's own, its
 * signatures, and its listing on a test's own area ({@see requireOn()}), made through the agreements part's
 * services as an operation would make them. The caller sets who is acting.
 */
final readonly class SignedAgreementFixture
{
    /** The title of the fixture's own agreement, which {@see current()} makes once and signs for each person. */
    public const string OWN_TITLE = 'Test participation agreement';

    /**
     * @param  ConnectionInterface  $database  The transaction each is made in.
     * @param  AgreementDocuments  $agreements  Reads an agreement's current version.
     * @param  AgreementFixture  $made  Makes the agreement.
     * @param  AgreementSignatures  $signatures  Records the signatures.
     * @param  AreaRequirements  $areaRequirements  Lists agreements on an area, and reads those the areas at the top list.
     * @param  Areas  $areas  Takes the area for update.
     * @param  MembershipDays  $days  The moment a person is asked whether they are current already.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AgreementDocuments $agreements,
        private AgreementFixture $made,
        private AgreementSignatures $signatures,
        private AreaRequirements $areaRequirements,
        private Areas $areas,
        private MembershipDays $days,
    ) {}

    /**
     * An agreement of its own, that must be signed and holds no membership.
     *
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for one that never runs out.
     * @param  string  $title  Its title.
     *
     * @throws \LogicException When it is refused.
     */
    public function agreement(?int $signatureLifetimeDays = null, string $title = 'Liability release'): Document
    {
        return $this->database->transaction(fn (): Document => $this->made->make($title, "A sample release.\nYou take part at your own risk.", false, $signatureLifetimeDays));
    }

    /**
     * Sign the current version of an agreement for a person: by themselves, and by a guardian of theirs where
     * one is given, which a person under 18 needs both of (AGR-8).
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian on record who signs too; null for none.
     * @param  bool  $own  Whether the person signs too; false for the guardian's part alone.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function sign(Document $agreement, Person $person, ?Person $guardian = null, bool $own = true): void
    {
        $this->database->transaction(function () use ($agreement, $person, $guardian, $own): void {
            $version = $this->agreements->currentVersions([$agreement])[$agreement->id];
            if ($guardian !== null) {
                self::accepted($this->signatures->recordSignature(new RecordSignatureRequest($version, $person, $guardian->display_name, AgreementSigningPlace::Portal, $guardian)));
            }
            if ($own) {
                self::accepted($this->signatures->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Portal)));
            }
        });
    }

    /**
     * Make each of some people current, by themselves, in every agreement the areas at the top list at this
     * moment (docs/design.md ACC-30), which hardware placed nowhere and a tool in no area require, whatever
     * other tests and the samples listed there, and in the fixture's own agreement, which it makes the first
     * time it is asked for. An agreement a person is current in already is not signed again.
     *
     * @param  Person  ...$people  Whom it is for.
     * @return Document The fixture's own agreement.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function current(Person ...$people): Document
    {
        $own = $this->own();
        $agreements = [$own->id => $own];
        foreach ($this->areaRequirements->agreementsAt(new AreaChain([])) as $agreement) {
            $agreements[$agreement->id] ??= $agreement;
        }
        $now = $this->days->now();
        foreach ($people as $person) {
            $current = $this->signatures->currentIn($person, array_values($agreements), $now);
            foreach ($agreements as $agreement) {
                if (! $current[$agreement->id]) {
                    $this->sign($agreement, $person);
                }
            }
        }

        return $own;
    }

    /**
     * List some agreements, in order, as a test's own area's whole list of requirements (docs/design.md ACC-30),
     * in a transaction under the area's lock. The caller sets who is acting.
     *
     * @param  Area  $area  The area, saved.
     * @param  Document  ...$agreements  The agreements, each signed and not retired.
     *
     * @throws \LogicException When the area is retired.
     */
    public function requireOn(Area $area, Document ...$agreements): void
    {
        $this->database->transaction(function () use ($area, $agreements): void {
            $locked = $this->areas->inUseForUpdate($area->public_id) ?? throw new \LogicException('A test lists agreements on an area that is retired.');
            $this->areaRequirements->set($locked, array_values(array_map(static fn (Document $agreement): RequirementToSet => new RequirementToSet(RequirementType::Agreement, $agreement), $agreements)));
        });
    }

    /**
     * The fixture's own agreement, found by its title, {@see OWN_TITLE}, and made where none is.
     *
     * @throws \LogicException When it is refused.
     */
    private function own(): Document
    {
        $publicId = $this->database->table('document_versions')->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->where('document_versions.title', self::OWN_TITLE)->orderBy('document_versions.id')->value('documents.public_id');
        $found = is_string($publicId) ? $this->agreements->find($publicId) : null;

        return $found ?? $this->agreement(null, self::OWN_TITLE);
    }

    /**
     * Stop at a refusal a fixture should never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $result  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A test agreement was refused: {$result->devMessage}");
        }

        return $result;
    }
}
