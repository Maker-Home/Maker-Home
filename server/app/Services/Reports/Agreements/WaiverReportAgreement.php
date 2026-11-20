<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Models\Documents\Document;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Reports\Lists\PeopleListReport;
use App\Support\PublicId;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;

/**
 * What the waiver reports share (docs/design.md AGR-9): the agreement a run reads, named by its document's
 * id or, left out, the waiver the setting names, as events ask it (AGR-4); the parameter of where each
 * person stood, as the people list takes it; and a moment written as a cell writes it. An id that names no
 * agreement in use, or no waiver set up while none is given, gives no agreement, so the run finds no rows,
 * as a list's report treats a filter it cannot match. It reads through the agreements' and the
 * registrations' own reads and writes nothing.
 */
final readonly class WaiverReportAgreement
{
    /** The name of the parameter that names the agreement. */
    public const string PARAMETER = 'documentId';

    /**
     * @param  AgreementDocuments  $agreements  An agreement in use, by its document's id.
     * @param  RegistrationChecks  $checks  The agreement that is the waiver.
     */
    public function __construct(
        private AgreementDocuments $agreements,
        private RegistrationChecks $checks,
    ) {}

    /**
     * The parameter that names the agreement.
     */
    public static function parameter(): ReportParameter
    {
        return new ReportParameter(self::PARAMETER, 'The agreement, by its document\'s id; left out, the waiver.');
    }

    /**
     * The parameter that keeps the rows to the people who stood so at the run's moment, with the choices
     * the people list gives it.
     */
    public static function standingParameter(): ReportParameter
    {
        return new ReportParameter('standing', 'Only the people who stood so, or none for those with no membership.', [...array_map(static fn (Standing $standing): string => $standing->value, Standing::cases()), PeopleListReport::NO_STANDING], filters: VisibilityClass::Account);
    }

    /**
     * The agreement a run reads: the one its parameter names, or the waiver where it names none; null
     * where the id names no agreement in use, or no waiver is set up.
     *
     * @param  ReportQuery  $query  The run's query.
     */
    public function of(ReportQuery $query): ?Document
    {
        $documentId = $query->parameter(self::PARAMETER);
        if ($documentId === null) {
            return $this->checks->waiverAgreement();
        }

        return PublicId::fromText($documentId) instanceof PublicId ? $this->agreements->find($documentId) : null;
    }

    /**
     * The waiver, the agreement every event that asks one asks; null where none is set up.
     */
    public function waiver(): ?Document
    {
        return $this->checks->waiverAgreement();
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
     * Where a person stood, as a cell and the standing parameter write it: the standing, or `none`.
     *
     * @param  ?Standing  $standing  The standing; null for none.
     */
    public static function standingOf(?Standing $standing): string
    {
        return $standing->value ?? PeopleListReport::NO_STANDING;
    }
}
