<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Http\Resources\Billing\BillingRenewalByInvoice;
use App\Models\Billing\InvoiceRenewal;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Which memberships renew by invoice (docs/design.md MIG-27, PAY-13): a member who pays by cash, by check
 * or by a transfer is invoiced on the billing day, the invoice is told to them when it is raised, and
 * nothing is charged to a saved method. The one reader and writer of `invoice_renewals`: a change is a new
 * row, and a membership's newest row says how it renews.
 */
final readonly class RenewalsByInvoice
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change is written in. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Whether a membership renews by invoice now.
     *
     * @param  Membership  $membership  The membership.
     */
    public function renewsByInvoice(Membership $membership): bool
    {
        return $this->newest($membership)->renews_by_invoice ?? false;
    }

    /**
     * Of some memberships, the public ids of those that renew by invoice now.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<string>
     */
    public function byInvoiceOf(array $memberships): array
    {
        $byKey = [];
        foreach ($memberships as $membership) {
            $byKey[$membership->id] = $membership->public_id;
        }
        if ($byKey === []) {
            return [];
        }
        $newest = [];
        foreach (InvoiceRenewal::query()->whereIn('membership_id', array_keys($byKey))->orderBy('id')->get() as $row) {
            $newest[$row->membership_id] = $row->renews_by_invoice;
        }

        return array_map(static fn (int $key): string => $byKey[$key], array_keys(array_filter($newest)));
    }

    /**
     * Have a membership renew by invoice, or be charged again. A change to how it renews already is
     * written as nothing, so the same call made twice is one change.
     *
     * @param  Membership  $membership  The membership.
     * @param  bool  $byInvoice  Whether it renews by invoice from now on.
     * @return bool Whether anything changed.
     */
    public function change(Membership $membership, bool $byInvoice): bool
    {
        return $this->connections->connection()->transaction(function () use ($membership, $byInvoice): bool {
            Membership::query()->whereKey($membership->id)->lockForUpdate()->first();
            if ($this->renewsByInvoice($membership) === $byInvoice) {
                return false;
            }
            (new InvoiceRenewal(['membership_id' => $membership->id, 'renews_by_invoice' => $byInvoice]))->save();

            return true;
        });
    }

    /**
     * The answer for how a membership renews now.
     *
     * @param  Membership  $membership  The membership.
     *
     * @throws \LogicException When its holder is not on file, which a holder never leaves.
     */
    public function answer(Membership $membership): BillingRenewalByInvoice
    {
        $holder = Person::query()->whereKey($membership->person_id)->first() ?? throw new \LogicException('A membership\'s holder is always on file.');

        return new BillingRenewalByInvoice($membership->publicId(), $holder->publicId(), $this->renewsByInvoice($membership));
    }

    /**
     * A membership's newest row; null where it has none.
     *
     * @param  Membership  $membership  The membership.
     */
    private function newest(Membership $membership): ?InvoiceRenewal
    {
        return InvoiceRenewal::query()->where('membership_id', $membership->id)->orderByDesc('id')->first();
    }
}
