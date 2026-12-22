<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * The steps of joining online and their words (docs/design.md MEM-4, D243): the details and the
 * agreements, one step, then the payment. Each agreement the purchase asks is still signed on a page of
 * its own after the details (D282). A person is sent on to the first agreement still to sign, and once none
 * is left, to the purchase's own page, which pays it. The first step names the agreements only where the
 * joining asks one: the purchase's own list once it is started, and before that whether any agreement
 * holds a membership that begins today.
 */
final class JoinSteps
{
    /** What the way back to the purchase's own page says. */
    public const string BACK_LABEL = 'Back to joining';

    /** The sentence a page says once an agreement is signed. */
    public const string SIGNED = 'Agreement signed';

    /** The step of giving one's details, where the joining asks no agreement. */
    public const string DETAILS = 'Your details';

    /** The step of giving one's details and signing the agreements, where the joining asks any. */
    public const string DETAILS_AND_AGREEMENTS = 'Your details and agreements';

    /** What a plan of one person covers, in words. */
    public const string ONE_PERSON = 'One adult';

    /** The step of paying. */
    public const string PAY = 'Pay';

    /**
     * The steps drawn, in order.
     *
     * @param  bool  $signs  Whether the joining asks an agreement.
     * @return list<string>
     */
    public static function steps(bool $signs): array
    {
        return [self::details($signs), self::PAY];
    }

    /**
     * The first step: the details, with the agreements where the joining asks any.
     *
     * @param  bool  $signs  Whether the joining asks an agreement.
     */
    public static function details(bool $signs): string
    {
        return $signs ? self::DETAILS_AND_AGREEMENTS : self::DETAILS;
    }

    /**
     * Whether a joining started now would ask an agreement: whether any holds a membership that begins
     * today, in the organization's time zone.
     *
     * @param  JoiningAgreements  $agreements  The agreements, as the API lists the documents that must be signed.
     * @param  OrganizationTime  $organization  The organization's time zone.
     * @param  ClockInterface  $clock  Now.
     */
    public static function asksAgreements(JoiningAgreements $agreements, OrganizationTime $organization, ClockInterface $clock): bool
    {
        $today = \DateTimeImmutable::createFromInterface($clock->now())->setTimezone($organization->zone())->format('Y-m-d');

        return $agreements->holdMembershipsOn($today);
    }

    /**
     * Whether a purchase asks any agreement, signed or not.
     *
     * @param  Purchase  $purchase  The purchase as read.
     */
    public static function purchaseAsks(Purchase $purchase): bool
    {
        return $purchase->agreements !== [];
    }

    /**
     * The first agreement the purchase still needs signed before it is paid.
     *
     * @param  Purchase  $purchase  The purchase as read.
     */
    public static function nextAgreement(Purchase $purchase): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->required && ! $agreement->signed) {
                return $agreement;
            }
        }

        return null;
    }

    /**
     * Where a person goes on to: the first agreement still to sign, or else the purchase's own page.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  Purchase  $purchase  The purchase as read.
     */
    public static function next(UrlGenerator $urls, Purchase $purchase): string
    {
        $agreement = self::nextAgreement($purchase);

        return $agreement === null
            ? self::purchasePage($urls, $purchase->id)
            : $urls->route('join.agreement', ['purchaseId' => $purchase->id, 'documentId' => $agreement->documentId, 'versionNumber' => $agreement->versionNumber], false);
    }

    /**
     * The purchase's own page.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  string  $purchaseId  The purchase's id.
     */
    public static function purchasePage(UrlGenerator $urls, string $purchaseId): string
    {
        return $urls->route('join.purchase', ['purchaseId' => $purchaseId], false);
    }

    /**
     * How many people a plan covers, in words; null for a plan of one person.
     *
     * @param  int  $peopleCovered  How many people it covers.
     */
    public static function covers(int $peopleCovered): ?string
    {
        return $peopleCovered > 1 ? 'Covers '.$peopleCovered.' people in one household' : null;
    }

    /**
     * Who a plan covers, as its card on the plans page says it: the people of a plan of several
     * ({@see covers()}), and {@see ONE_PERSON} for a plan of one.
     *
     * @param  int  $peopleCovered  How many people it covers.
     */
    public static function people(int $peopleCovered): string
    {
        return self::covers($peopleCovered) ?? self::ONE_PERSON;
    }
}
