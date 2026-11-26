<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Agreements\AgreementActivity;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use Illuminate\Database\Eloquent\Builder;

/**
 * The agreement lines of a person's activity (docs/design.md ADM-2, R525, AGR-3, AGR-8): each signature
 * for them, a voided one included and marked, at the moment it was signed, read in one statement with
 * its agreement and version. Lines at one moment come by the signature's id, the greater first, compared
 * byte by byte. A line names the agreement, the version, who signed and where, and never the name as
 * signed or a scan.
 */
final readonly class AgreementActivitySource implements ActivitySource
{
    /** How a bound's moment is written into a statement: to the microsecond, with its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Agreement;
    }

    /**
     * The permission that shows its lines: seeing the person's agreements.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return false;
    }

    /**
     * The person's signatures, counted in one statement.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount(self::signatures($person));
    }

    /**
     * The person's signatures, each with its version and document joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<AgreementSignature>
     */
    private static function signatures(Person $person): Builder
    {
        return AgreementSignature::query()
            ->join('document_versions', 'document_versions.id', '=', 'agreement_signatures.document_version_id')
            ->join('documents', 'documents.id', '=', 'document_versions.document_id')
            ->where('agreement_signatures.person_id', $person->id);
    }

    /**
     * The person's signatures that the bound lets through, newest first, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        $query = self::signatures($person)
            ->select(['agreement_signatures.*', 'documents.public_id as document_public_id', 'document_versions.title as version_title', 'document_versions.number as version_number'])
            ->withExists('void');
        self::bounded($query, $bound);
        $lines = [];
        foreach ($query->orderByDesc('agreement_signatures.signed_at')->orderByRaw('agreement_signatures.public_id COLLATE "C" DESC')->limit($limit)->get() as $signature) {
            $facts = [
                'documentId' => (string) $signature->getAttribute('document_public_id'),
                'agreement' => (string) $signature->getAttribute('version_title'),
                'version' => (string) $signature->getAttribute('version_number'),
                'signer' => $signature->signer()->value,
                'place' => $signature->place->value,
            ];
            if ($signature->getAttribute('void_exists') === true) {
                $facts['voided'] = 'true';
            }
            $lines[] = new ActivityLine(AgreementActivity::Signed, $signature->signed_at->toDateTimeImmutable(), $signature->publicId(), $facts);
        }

        return $lines;
    }

    /**
     * Keep a query to the signatures a bound lets through.
     *
     * @param  Builder<AgreementSignature>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     */
    private static function bounded(Builder $query, ActivityBound $bound): void
    {
        if ($bound->moment === null) {
            return;
        }
        if ($bound->afterRecordId === null) {
            $query->where('agreement_signatures.signed_at', $bound->momentIncluded ? '<=' : '<', $bound->moment->format(self::MOMENT_FORMAT));

            return;
        }
        $after = $bound->afterRecordId->value;
        $moment = $bound->moment->format(self::MOMENT_FORMAT);
        $query->where(static fn (Builder $older): Builder => $older->where('agreement_signatures.signed_at', '<', $moment)->orWhere(static fn (Builder $same): Builder => $same->where('agreement_signatures.signed_at', '=', $moment)->whereRaw('agreement_signatures.public_id COLLATE "C" < ?', [$after])));
    }
}
