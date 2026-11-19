<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\Agreement;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Settings\StoredSettings;
use App\Support\Agreements\NewAgreement;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Database\ConnectionInterface;

/**
 * Liability waivers for tests (docs/design.md AGR-3, AGR-4, AGR-8): a waiver of a test's own, and its
 * signatures, made through the agreements part's services as an operation would make them. Which agreement
 * is the waiver is the setting the caller names it in, or that {@see current()} names it in where none is
 * named. The caller sets who is acting.
 */
final readonly class WaiverFixture
{
    /**
     * @param  ConnectionInterface  $database  The transaction each is made in.
     * @param  AgreementBook  $agreements  Makes the waiver, and reads its current version.
     * @param  AgreementSignatures  $signatures  Records the signatures.
     * @param  RegistrationChecks  $checks  Which agreement is named as the waiver.
     * @param  SettingFixture  $settings  Names a waiver where none is named.
     * @param  SettingsReader  $reader  The settings read, read again once a waiver is named.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AgreementBook $agreements,
        private AgreementSignatures $signatures,
        private RegistrationChecks $checks,
        private SettingFixture $settings,
        private SettingsReader $reader,
    ) {}

    /**
     * A waiver of its own, with a key no other has.
     *
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for one that never runs out.
     *
     * @throws \LogicException When it is refused.
     */
    public function waiver(?int $signatureLifetimeDays = null): Agreement
    {
        return self::accepted($this->database->transaction(fn (): Agreement|Refusal => $this->agreements->create(new NewAgreement('waiver'.bin2hex(random_bytes(5)), 'Liability waiver', "A sample waiver.\nYou take part at your own risk.", false, $signatureLifetimeDays))));
    }

    /**
     * Sign the current version of a waiver for a person: by themselves, and by a guardian of theirs where one
     * is given, which a person under 18 needs both of (AGR-8).
     *
     * @param  Agreement  $waiver  The waiver.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian on record who signs too; null for none.
     * @param  bool  $own  Whether the person signs too; false for the guardian's part alone.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function sign(Agreement $waiver, Person $person, ?Person $guardian = null, bool $own = true): void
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
     * in the stored settings first where none is named.
     *
     * @param  Person  ...$people  Whom it is for.
     *
     * @throws \LogicException When a signature is refused.
     */
    public function current(Person ...$people): Agreement
    {
        $waiver = $this->checks->waiverAgreement();
        if ($waiver === null) {
            $waiver = $this->waiver();
            $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $waiver->key);
            if ($this->reader instanceof StoredSettings) {
                $this->reader->refresh();
            }
        }
        foreach ($people as $person) {
            $this->sign($waiver, $person);
        }

        return $waiver;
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
