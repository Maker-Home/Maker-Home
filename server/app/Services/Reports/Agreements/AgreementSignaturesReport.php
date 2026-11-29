<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Every signature of the agreements given in a period (docs/design.md AGR-9, AGR-2, AGR-8, REP-4): who signed
 * which agreement and version, as whom, in what name, where and when, at a check-in tablet the type of
 * credential shown and who had pointed it, the newest first. The agreement is the one its parameter names,
 * or each agreement the areas at the top list as the lists stand when it is run ({@see ReportAgreements}),
 * read together. A signature a merge voided is listed and marked, since every signature
 * stays on record, and a signature stays in the report whatever is later deleted of its person.
 *
 * It holds personal data: a row is the signature's person's, and the engine gives it only to a caller who
 * holds the permission that reads that person's agreements, a person holding it for their own and their
 * child's alone given theirs alone. A signature's moment is in its row, so a past period tells nothing
 * more. The signatures are read a batch at a time, each batch's people and versions read together, so a
 * run costs a few reads for each batch and not for each signature. It stores nothing.
 */
final readonly class AgreementSignaturesReport implements ReportDefinition
{
    /** How many signatures are read together. */
    private const int BATCH = 500;

    /**
     * @param  MembershipDays  $days  The first moment of the period's first day.
     * @param  ReportAgreements  $agreement  The agreements a run reads.
     */
    public function __construct(
        private MembershipDays $days,
        private ReportAgreements $agreement,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'agreementSignatures';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Agreement signatures';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every signature given in a period of each agreement the areas at the top list, or of the one chosen: who signed which agreement and version, as whom, where and when. The lists are read as they stand when the report is run.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Agreement', 'The agreement chosen, or each agreement the areas at the top list as the lists stand when the report is run, by its title now.'),
            new ReportNumber('Signature', 'One part of an agreement signed, of one of its versions, given on a day of the period in the organization\'s time zone, up to the end of its last day, or now where that is today.'),
            new ReportNumber('Signed as', 'Whose part it gave: the person\'s own, or a parent\'s or guardian\'s for a person under 18.'),
            new ReportNumber('Credential shown', 'At a check-in tablet, the type of credential the person was checked in by, as it was at signing; blank where none was shown, and at every other place.'),
            new ReportNumber('Tablet pointed by', 'At a check-in tablet, who had pointed it at the class when the agreement was signed; blank where nobody on record had, and at every other place.'),
            new ReportNumber('Voided', 'Whether a merge of two records voided it, so it no longer counts. It stays on record.'),
        ];
    }

    /**
     * The agreement, and whose part was signed.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            ReportAgreements::parameter(),
            new ReportParameter('signer', 'Only the signatures given as the person\'s own part, with person; only those given by a parent or guardian, with guardian.', array_map(static fn (AgreementSigner $signer): string => $signer->value, AgreementSigner::cases()), filters: VisibilityClass::Name),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            ReportAgreements::column(),
            new ReportColumn('version', 'Version', ReportColumnType::Integer),
            new ReportColumn('signer', 'Signed as', ReportColumnType::Text),
            new ReportColumn('nameAsSigned', 'Name as signed', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('place', 'Place', ReportColumnType::Text),
            new ReportColumn('credentialType', 'Credential shown', ReportColumnType::Text),
            new ReportColumn('pointedBy', 'Tablet pointed by', ReportColumnType::Text, VisibilityClass::Admin),
            new ReportColumn('signedAt', 'Signed', ReportColumnType::Text),
            new ReportColumn('voided', 'Voided', ReportColumnType::Boolean),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads a person's agreements.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView];
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells a person's name.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A signature's moment is in its row, as the signature's answer gives it.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * The signatures of the agreements' versions given from the period's first moment to the query's
     * moment, the newest first, then by row key, a batch at a time. No agreement to read finds no rows.
     *
     * @param  ReportQuery  $query  The period and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $agreements = $this->agreement->of($query);
        if ($agreements === []) {
            return [];
        }
        $titles = $this->agreement->titles($agreements);
        $signer = $query->parameter('signer');
        $signatures = AgreementSignature::query()
            ->whereIn('document_version_id', DocumentVersion::query()->select('id')->whereIn('document_id', array_map(static fn (Document $agreement): int => $agreement->id, $agreements)))
            ->where('signed_at', '>=', $this->days->startOf($query->from)->format(AgreementSignatures::MOMENT_FORMAT))
            ->where('signed_at', '<=', $query->atText())
            ->withExists('void')
            ->orderByDesc('signed_at')->orderBy('id');
        $rows = [];
        foreach ($signatures->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<AgreementSignature> $batch */
            $batch = array_values($chunk->all());
            /** @var array<int, Person> $people */
            $people = Person::query()->whereKey(array_values(array_unique(array_merge(
                array_map(static fn (AgreementSignature $signature): int => $signature->person_id, $batch),
                array_values(array_filter(array_map(static fn (AgreementSignature $signature): ?int => $signature->pointed_by_person_id, $batch))),
            ))))->get()->keyBy('id')->all();
            /** @var array<int, DocumentVersion> $versions */
            $versions = DocumentVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->document_version_id, $batch))))->get(['id', 'document_id', 'number'])->keyBy('id')->all();
            foreach ($batch as $signature) {
                $part = $signature->signer();
                if ($signer !== null && $part->value !== $signer) {
                    continue;
                }
                $person = $people[$signature->person_id] ?? throw new \LogicException('A signature is for a person on file.');
                $rows[] = new ReportRowValues($person->publicId(), [
                    'person' => $person->display_name,
                    ReportAgreements::COLUMN => $titles[$versions[$signature->document_version_id]->document_id],
                    'version' => $versions[$signature->document_version_id]->number,
                    'signer' => $part->value,
                    'nameAsSigned' => $signature->name_as_signed,
                    'place' => $signature->place->value,
                    'credentialType' => $signature->credential_type?->value,
                    'pointedBy' => $signature->pointed_by_person_id === null ? null : ($people[$signature->pointed_by_person_id] ?? throw new \LogicException('Who pointed a tablet is a person on file.'))->display_name,
                    'signedAt' => ReportAgreements::moment($signature->signed_at),
                    'voided' => $signature->getAttribute('void_exists') === true,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }
}
