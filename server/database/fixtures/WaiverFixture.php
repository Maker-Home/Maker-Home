<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\SettingsReader;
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
use App\Services\Registrations\RegistrationChecks;
use App\Services\Settings\StoredSettings;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Requirements\RequirementToSet;
use Illuminate\Database\ConnectionInterface;

/**
 * Liability waivers for tests (docs/design.md AGR-3, AGR-4, AGR-8): a waiver of a test's own, and its
 * signatures, made through the agreements part's services as an operation would make them. Which agreement
 * is the waiver is the setting the caller names it in, or that {@see current()} names it in where none is
 * named, and an agreement listed on a test's own area ({@see requireOn()}). The caller sets who is acting.
 */
final readonly class WaiverFixture
{
    /**
     * @param  ConnectionInterface  $database  The transaction each is made in.
     * @param  AgreementDocuments  $agreements  Reads the waiver's current version.
     * @param  AgreementFixture  $made  Makes the waiver.
     * @param  AgreementSignatures  $signatures  Records the signatures.
     * @param  RegistrationChecks  $checks  Which agreement is named as the waiver.
     * @param  SettingFixture  $settings  Names a waiver where none is named.
     * @param  SettingsReader  $reader  The settings read, read again once a waiver is named.
     * @param  AreaRequirements  $areaRequirements  Lists agreements on an area, and reads those the areas at the top list.
     * @param  Areas  $areas  Takes the area for update.
     * @param  MembershipDays  $days  The moment a person is asked whether they are current already.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AgreementDocuments $agreements,
        private AgreementFixture $made,
        private AgreementSignatures $signatures,
        private RegistrationChecks $checks,
        private SettingFixture $settings,
        private SettingsReader $reader,
        private AreaRequirements $areaRequirements,
        private Areas $areas,
        private MembershipDays $days,
    ) {}

    /**
     * A waiver of its own.
     *
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for one that never runs out.
     *
     * @throws \LogicException When it is refused.
     */
    public function waiver(?int $signatureLifetimeDays = null): Document
    {
        return $this->database->transaction(fn (): Document => $this->made->make('Liability waiver', "A sample waiver.\nYou take part at your own risk.", false, $signatureLifetimeDays));
    }

    /**
     * Sign the current version of a waiver for a person: by themselves, and by a guardian of theirs where one
     * is given, which a person under 18 needs both of (AGR-8).
     *
     * @param  Document  $waiver  The waiver.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian on record who signs too; null for none.
     * @param  bool  $own  Whether the person signs too; false for the guardian's part alone.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function sign(Document $waiver, Person $person, ?Person $guardian = null, bool $own = true): void
    {
        $this->database->transaction(function () use ($waiver, $person, $guardian, $own): void {
            $version = $this->agreements->currentVersions([$waiver])[$waiver->id];
            if ($guardian !== null) {
                self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $guardian->display_name, AgreementSigningPlace::Portal, $guardian)));
            }
            if ($own) {
                self::accepted($this->signatures->record(new SignatureToRecord($version, $person, $person->display_name, AgreementSigningPlace::Portal)));
            }
        });
    }

    /**
     * Make each of some people current in the waiver that is named, by themselves, naming a waiver of its own
     * in the stored settings first where none is named; and in every agreement the areas at the top list at
     * this moment (docs/design.md ACC-30), which hardware placed nowhere and a tool in no area require,
     * whatever other tests and the samples listed there. An agreement a person is current in already is not
     * signed again.
     *
     * @param  Person  ...$people  Whom it is for.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function current(Person ...$people): Document
    {
        $waiver = $this->checks->waiverAgreement();
        if ($waiver === null) {
            $waiver = $this->waiver();
            $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $waiver->public_id);
            if ($this->reader instanceof StoredSettings) {
                $this->reader->refresh();
            }
        }
        $agreements = [$waiver->id => $waiver];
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

        return $waiver;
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
     * Stop at a refusal a fixture should never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $answer  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample waiver was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
