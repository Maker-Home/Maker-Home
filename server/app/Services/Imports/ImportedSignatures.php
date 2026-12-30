<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Records the signatures a source holds for its people (MIG-2, AGR-2, MIG-22), through the
 * agreements part, once every person and membership of the run is placed.
 *
 * Which agreement here a source's field stands for is the source's own setting, which names the agreement
 * by its id here, so nothing of it is in the code. For each person placed whose record names an agreement,
 * the person's own signature of it is recorded, at the place `imported`, in the name the source gives
 * them, on the day the source gives for the signature, else the first day the source says the person ever
 * became a member, else the run's day. It is of the version in force on that day: the newest made by then,
 * else the first. A person who has any signature of the agreement on record, brought or given here, is left
 * as they are, so a second run records nothing again and nothing given here is overwritten. A person under
 * 18 is given their own part alone, and stays not current until a guardian signs too (AGR-8).
 *
 * An id that names no agreement here, or one retired, is listed once for the run; a day that is not one,
 * or a day after today, is listed by the person and brings nothing; a signature the agreements part
 * refuses, as one for a person outside the agreement's audience, is listed by the person with its words.
 * Nothing is announced (MIG-22). Each signature is a transaction of its own; a dry run records it inside
 * the run's own transaction, which is rolled back, and counts the same.
 */
final readonly class ImportedSignatures
{
    /**
     * @param  ImportLinks  $links  The person a record is linked to.
     * @param  AgreementDocuments  $agreements  The agreement an id names.
     * @param  AgreementRepository  $signatures  Records each signature.
     * @param  MembershipDays  $days  The run's day, and a day's first moment where the organization is.
     * @param  ConnectionResolverInterface  $connections  Each signature's transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private ImportLinks $links,
        private AgreementDocuments $agreements,
        private AgreementRepository $signatures,
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Record what the source's people's records say they signed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, where a day is corrected.
     * @param  list<ImportedRecord>  $people  The records of people read.
     * @param  list<ImportedRecord>  $memberships  The records of memberships read, which give the first day each person became a member.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $pluginId, string $sourceName, array $people, array $memberships, ImportTally $tally): void
    {
        $joined = self::joinedOn($memberships);
        $today = $this->days->today();
        /** @var array<string, ?Document> $found Each agreement named, by its id, or null for an id that names none. */
        $found = [];
        foreach ($people as $record) {
            $imported = ImportedPerson::from($record);
            if (is_string($imported) || $imported->signatures === []) {
                continue;
            }
            $link = $this->links->find($pluginId, ImportLinkType::Person, $imported->externalId);
            $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
            if ($person === null) {
                // The person's own record is listed as not placed already.
                continue;
            }
            foreach ($imported->signatures as $agreementId => $signedOn) {
                $agreementId = (string) $agreementId;
                if (! array_key_exists($agreementId, $found)) {
                    $found[$agreementId] = $this->agreements->find($agreementId);
                    if ($found[$agreementId] === null) {
                        $tally->differenceOnce(ImportType::People->value, '', "The source's settings name {$agreementId} as an agreement here, and no agreement in use has that id, so no signature of it is brought.", new LineDetails(step: "Correct the agreement's id in the import's settings"));
                    }
                }
                $agreement = $found[$agreementId];
                if ($agreement === null) {
                    continue;
                }
                $day = $signedOn ?? $joined[$imported->externalId] ?? $today;
                if (ImportFields::day(['day' => $day], 'day') === false || $day > $today) {
                    $tally->unplaced(ImportType::People->value, $imported->externalId, "The day their signature of {$this->titleOf($agreement)} was given at the source is not a day up to today, so the signature is not brought.", false, $person->id, PeopleImport::personLine("Correct it at {$sourceName}", ImportStepPlace::Source));

                    continue;
                }
                $outcome = $this->record($person, $agreement, $imported->name, $day, $imported->externalId, $tally);
                if ($outcome !== null) {
                    $tally->count($outcome);
                }
            }
        }
    }

    /**
     * Record one signature, where the person has none of the agreement on record, and say what came of it:
     * made, or unchanged; null for one refused, which is listed and counted already.
     *
     * @param  Person  $person  Whom it is for.
     * @param  Document  $agreement  The agreement, in use.
     * @param  string  $name  The person's name as the source gives it.
     * @param  string  $day  The day it was signed, `Y-m-d`, up to today.
     * @param  string  $reference  The source's id for the person's record.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function record(Person $person, Document $agreement, string $name, string $day, string $reference, ImportTally $tally): ?ImportOutcome
    {
        return $this->connections->connection()->transaction(function () use ($person, $agreement, $name, $day, $reference, $tally): ?ImportOutcome {
            $versions = DocumentVersion::query()->where('document_id', $agreement->id)->select('id');
            if (AgreementSignature::query()->where('person_id', $person->id)->whereIn('document_version_id', $versions)->exists()) {
                return ImportOutcome::Unchanged;
            }
            $signed = $this->signatures->recordSignature(new RecordSignatureRequest($this->versionOn($agreement, $day), $person, $name, AgreementSigningPlace::Imported, null, $this->days->startOf($day)));
            if ($signed instanceof Refusal) {
                $tally->unplaced(ImportType::People->value, $reference, "Their signature of {$this->titleOf($agreement)} is not brought: {$signed->message}", false, $person->id, PeopleImport::personLine('Correct it here', ImportStepPlace::Here));

                return null;
            }

            return ImportOutcome::Made;
        });
    }

    /**
     * An agreement's title, as its current version gives it.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function titleOf(Document $agreement): string
    {
        return $this->agreements->currentVersions([$agreement])[$agreement->id]->title;
    }

    /**
     * The version of an agreement in force on a day: the newest made by the day's end, else the first.
     *
     * @param  Document  $agreement  The agreement.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function versionOn(Document $agreement, string $day): DocumentVersion
    {
        $next = $this->days->startOf($day)->modify('+1 day');
        $inForce = DocumentVersion::query()->where('document_id', $agreement->id)->where('created_at', '<', $next)->orderByDesc('number')->first();

        return $inForce ?? DocumentVersion::query()->where('document_id', $agreement->id)->orderBy('number')->firstOrFail();
    }

    /**
     * The first day the source says each person ever became a member, by the source's id for the person:
     * the earliest of their records.
     *
     * @param  list<ImportedRecord>  $memberships  The records of memberships read.
     * @return array<string, string>
     */
    private static function joinedOn(array $memberships): array
    {
        $days = [];
        foreach ($memberships as $record) {
            $person = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            $day = ImportFields::day($record->fields, ImportFields::MEMBER_SINCE);
            if ($person !== null && is_string($day) && (! isset($days[$person]) || $day < $days[$person])) {
                $days[$person] = $day;
            }
        }

        return $days;
    }
}
