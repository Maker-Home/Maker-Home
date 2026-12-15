<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CarriedPermission;
use App\ApiClient\CertificationHolding;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\CertificationNeededBy;
use App\ApiClient\CertificationState;
use App\ApiClient\DocumentSummary;
use App\Support\Admin\MembershipWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * A person's certifications as the profile's card draws them (docs/design.md POR-9, CERT-6, CERT-7), one
 * line for each holding `listPersonCertificationHoldings` gives: those that count now first, then those
 * that have stopped counting, each group in the server's order, by the certification's name. Every state
 * and day is the answer's own: where a holding stands is its `state`, the day it ends its `validUntil`,
 * the day it was revoked its revocation's. Where the state says it may be renewed now, due for renewal or
 * expired and still within the time it can be renewed, and the certification has a refresher program, the
 * line links that program's page. Under one that counts and carries permissions, as its
 * `carriedPermissions` says, the line says what stops with it (CERT-8): "When it expires you also lose:",
 * then each permission to a line by the short words the server gives, as the server's own warning lists
 * them; nothing where the server gives no `carriedPermissions`, as it gives a guardian none. Under one that counts and that roles the person holds need,
 * as its `neededBy` says where the server gives it (PRM-7), one line for each: "Your role {role} stops
 * working when it expires."; nothing where the server leaves `neededBy` out. Each line carries the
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
     * @param  UrlGenerator  $urls  The program's page in the portal.
     * @return list<array{name: string, counts: bool, when: string, renew: ?array{href: string, program: string}, loses: ?list<string>, roles: list<string>, documents: list<DocumentSummary>}>
     */
    public static function of(CertificationHoldingList $holdings, \DateTimeZone $zone, UrlGenerator $urls): array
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
                    'href' => $urls->route('portal.classes.program', ['programId' => $refresher->program->id], false),
                    'program' => $refresher->program->name,
                ] : null,
                'loses' => $counts && ($holding->carriedPermissions ?? []) !== [] ? self::loses($holding->carriedPermissions ?? []) : null,
                'documents' => $holding->documents,
                'roles' => $counts ? array_map(static fn (CertificationNeededBy $role): string => 'Your role '.$role->name.' stops working when it expires.', $holding->neededBy ?? []) : [],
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
     * What a holding that counts takes with it when it expires: each permission's short words as the
     * server gives them, one to a line under "When it expires you also lose:".
     *
     * @param  list<CarriedPermission>  $carried  The permissions it carries, each with its short words.
     * @return list<string>
     */
    private static function loses(array $carried): array
    {
        return array_map(static fn (CarriedPermission $permission): string => $permission->summary, $carried);
    }
}
