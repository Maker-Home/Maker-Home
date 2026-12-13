<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Reports\ReportColumnType;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Reports\Lists\PeopleListReport;
use App\Support\Areas\AreaChain;
use App\Support\PublicId;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;

/**
 * What the agreement reports share (docs/design.md AGR-9, AGR-4): the agreements a run reads, one named by its
 * document's id or, left out, each agreement required for membership, for classes and events or for entering
 * the building and using tools, and each the areas at the top list, as the ticks and the lists stand when the
 * report is run ({@see PlaceAgreementsReader::agreementsAt()}, the one read of what a place requires); the column that
 * names a row's agreement; the parameter of where each person stood, as the people list takes it; and a
 * moment written as a cell writes it. An id that names no agreement in use, or no agreement listed while
 * none is given, gives no agreement, so the run finds no rows, as a list's report treats a filter it cannot
 * match. It reads through the agreements' and the areas' own reads and writes nothing.
 */
final readonly class ReportAgreements
{
    /** The name of the parameter that names the agreement. */
    public const string PARAMETER = 'documentId';

    /** The key of the column that names a row's agreement. */
    public const string COLUMN = 'agreement';

    /**
     * @param  AgreementDocuments  $agreements  An agreement in use, by its document's id, and each one's current version.
     * @param  PlaceAgreementsReader  $places  What a door at the top asks.
     */
    public function __construct(
        private AgreementDocuments $agreements,
        private PlaceAgreementsReader $places,
    ) {}

    /**
     * The parameter that names the agreement.
     */
    public static function parameter(): ReportParameter
    {
        return new ReportParameter(self::PARAMETER, 'The agreement, by its document\'s id; left out, each agreement required for membership, events or access, and each the areas at the top list.');
    }

    /**
     * The column that names a row's agreement, by its title at its current version.
     */
    public static function column(): ReportColumn
    {
        return new ReportColumn(self::COLUMN, 'Agreement', ReportColumnType::Text);
    }

    /**
     * The parameter that keeps the rows to the people who stood so at the run's moment, with the choices
     * the people list gives it.
     */
    public static function standingParameter(): ReportParameter
    {
        return new ReportParameter('status', 'Only the people who stood so, or none for those with no membership.', [...array_map(static fn (MembershipStatus $status): string => $status->value, MembershipStatus::cases()), PeopleListReport::NO_STANDING], filters: VisibilityClass::Account);
    }

    /**
     * The agreements a run reads, in order: the one its parameter names, or, where it names none, each
     * agreement required for membership or for classes and events, in the order they were made, then what a
     * door at the top asks now, as {@see PlaceAgreementsReader::agreementsAt()} orders it, each once. Empty
     * where the id names no agreement in use, or none is required or listed.
     *
     * @param  ReportQuery  $query  The run's query.
     * @return list<Document>
     */
    public function of(ReportQuery $query): array
    {
        $documentId = $query->parameter(self::PARAMETER);
        if ($documentId === null) {
            $agreements = [];
            foreach ([...$this->agreements->requiredFor(AgreementRequiredFor::Membership, AgreementRequiredFor::Events), ...$this->askedAtTheTop()] as $agreement) {
                $agreements[$agreement->id] ??= $agreement;
            }

            return array_values($agreements);
        }
        $agreement = PublicId::fromText($documentId) instanceof PublicId ? $this->agreements->find($documentId) : null;

        return $agreement === null ? [] : [$agreement];
    }

    /**
     * Each agreement a door at the top asks now, in its order: those required for entering the building and
     * using tools, then those the areas at the top list; empty where none is.
     *
     * @return list<Document>
     */
    public function askedAtTheTop(): array
    {
        return $this->places->agreementsAt(new AreaChain([]));
    }

    /**
     * The title of each of some agreements at its current version, in one statement.
     *
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, string> By the agreements' row keys.
     */
    public function titles(array $agreements): array
    {
        return array_map(static fn (DocumentVersion $version): string => $version->title, $this->agreements->currentVersions($agreements));
    }

    /**
     * A moment as a cell writes it, in UTC.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * Some parts of an agreement as a cell writes them, joined with `, ` in the order given, the person's
     * own first; null for none.
     *
     * @param  list<AgreementSigner>  $parts  The parts.
     */
    public static function parts(array $parts): ?string
    {
        return $parts === [] ? null : implode(', ', array_map(static fn (AgreementSigner $part): string => $part->value, $parts));
    }

    /**
     * Where a person stood, as a cell and the status parameter write it: the status, or `none`.
     *
     * @param  ?MembershipStatus  $status  The status; null for none.
     */
    public static function standingOf(?MembershipStatus $status): string
    {
        return $status->value ?? PeopleListReport::NO_STANDING;
    }
}
