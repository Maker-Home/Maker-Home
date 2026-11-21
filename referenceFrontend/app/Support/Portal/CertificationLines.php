<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationNeededBy;
use App\ApiClient\CertificationState;
use App\ApiClient\DocumentSummary;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Roles\PowerWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * A person's certifications as the profile's card draws them (docs/design.md POR-9, CERT-6, CERT-7), one
 * line for each holding `listPersonCertificationHoldings` gives: those that count now first, then those
 * that have stopped counting, each group in the server's order, by the certification's name. Every state
 * and day is the answer's own: where a holding stands is its `state`, the day it ends its `validUntil`,
 * the day it was revoked its revocation's. Where the state says it may be renewed now, due for renewal or
 * expired and still within the time it can be renewed, and the certification has a refresher course, the
 * line links that course's page. Under one that counts and carries permissions, as its `carries` says, the
 * line says what stops with it (CERT-8): "When it runs out you also lose: {permissions}.", each by the
 * catalogue's meaning where the page could read the catalogue, and their count where it could not; a page
 * that gives no meanings draws no such line. Under one that counts and that roles the person holds need,
 * as its `neededBy` says where the server gives it (PRM-7), one line for each: "Your role {role} stops
 * working when it runs out."; nothing where the server leaves `neededBy` out. Each line carries the
 * documents its certification carries as the holding gives them (CNT-7), which the server gives only
 * while the certification can still be the person's, so the card draws each it is given.
 */
final readonly class CertificationLines
{
    /**
     * The lines of the card, counting first.
     *
     * @param  CertificationHoldingList  $holdings  The person's holdings, as the server lists them.
     * @param  \DateTimeZone  $zone  The organization's time zone, for the day a holding was revoked.
     * @param  UrlGenerator  $urls  The course's page in the portal.
     * @param  ?array<string, string>  $meanings  The catalogue's meaning of each permission, by key, for what a holding carries; null to say nothing of it.
     * @return list<array{name: string, counts: bool, when: string, renew: ?array{href: string, course: string}, loses: ?string, roles: list<string>, documents: list<DocumentSummary>}>
     */
    public static function of(CertificationHoldingList $holdings, \DateTimeZone $zone, UrlGenerator $urls, ?array $meanings = null): array
    {
        $counting = [];
        $stopped = [];
        foreach ($holdings->items as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            $counts = $state === CertificationState::Current || $state === CertificationState::DueForRenewal;
            $refresher = $holding->refresher;
            $renewable = $state === CertificationState::DueForRenewal || $state === CertificationState::Expired;
            $line = [
                'name' => $holding->certification->name,
                'counts' => $counts,
                'when' => self::when($holding, $state, $zone),
                'renew' => $renewable && $refresher !== null ? [
                    'href' => $urls->route('portal.classes.course', ['courseId' => $refresher->course->id], false),
                    'course' => $refresher->course->name,
                ] : null,
                'loses' => $counts && $meanings !== null && ($holding->carries ?? []) !== []
                    ? 'When it runs out you also lose: '.PowerWords::permissions($holding->carries ?? [], $meanings).'.' : null,
                'documents' => $holding->documents,
                'roles' => $counts ? array_map(static fn (CertificationNeededBy $role): string => 'Your role '.$role->name.' stops working when it runs out.', $holding->neededBy ?? []) : [],
            ];
            if ($counts) {
                $counting[] = $line;
            } else {
                $stopped[] = $line;
            }
        }

        return [...$counting, ...$stopped];
    }

    /**
     * When the holding ends or ended: "Expires 4 Nov 2030" or "Does not expire" while it counts, "Expired
     * 4 Nov 2026" once its period is past, "Revoked 4 Nov 2026" once revoked; nothing where the answer
     * gives no day for its state.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  CertificationState|null  $state  Where it stands, null for a state this frontend does not know.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    private static function when(CertificationHolding $holding, ?CertificationState $state, \DateTimeZone $zone): string
    {
        return match ($state) {
            CertificationState::Current, CertificationState::DueForRenewal => $holding->validUntil === null ? 'Does not expire' : 'Expires '.MembershipWords::day($holding->validUntil),
            CertificationState::Expired, CertificationState::Lapsed => $holding->validUntil === null ? '' : 'Expired '.MembershipWords::day($holding->validUntil),
            CertificationState::Revoked => $holding->revocation === null ? '' : 'Revoked '.MembershipWords::day($holding->revocation->revokedAt->setTimezone($zone)->format('Y-m-d')),
            null => '',
        };
    }

    /**
     * Whether a holding that counts carries permissions, so that the page reads the catalogue to name them.
     *
     * @param  CertificationHoldingList  $holdings  The person's holdings, as the server lists them.
     */
    public static function carryAny(CertificationHoldingList $holdings): bool
    {
        foreach ($holdings->items as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if (($state === CertificationState::Current || $state === CertificationState::DueForRenewal) && ($holding->carries ?? []) !== []) {
                return true;
            }
        }

        return false;
    }
}
