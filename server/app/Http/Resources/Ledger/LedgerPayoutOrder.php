<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerPayoutOrderState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Ledger\PayoutOrderView;
use App\Support\PublicId;

/**
 * An order to pay a person's credit out to them outside the system, as the API gives it (PAY-41):
 * the amount, how it is paid, the note, and where it stands: confirmed, waiting, or lapsed once
 * it has waited too long, worked out when it is read. The credit is spent when it is confirmed, and not
 * before. Every field is the payer's money (PRM-15), and who ordered and who confirmed
 * it are the admin class (SEC-10). The payer is named whole, by id and name, so it is given only to a
 * caller who may see both.
 */
#[Example(['id' => 'Bs5kD8tL', 'method' => 'cash', 'note' => 'Paid out at the front desk.', 'state' => 'confirmed', 'orderedAt' => '2030-05-04T18:30:00Z', 'confirmedAt' => '2030-05-05T17:00:00Z', 'orderedByPersonId' => 'Ug3wK7bN', 'confirmedByPersonId' => 'Ug3wK7bN'])]
final readonly class LedgerPayoutOrder implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The order's id.
     * @param  Reference  $payer  The person whose credit is paid out, named whole.
     * @param  Money  $amount  How much.
     * @param  LedgerExternalMethod  $method  How it is paid.
     * @param  ?string  $note  The note; null for none.
     * @param  LedgerPayoutOrderState  $state  Where it stands now.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?\DateTimeInterface  $confirmedAt  When it was confirmed as made; null while it waits.
     * @param  ?PublicId  $orderedByPersonId  The admin who ordered it; null where an integration key did.
     * @param  ?Reference  $orderedByIntegrationKey  The integration key that ordered it, where a key did; null where a person did.
     * @param  ?PublicId  $confirmedByPersonId  The admin who confirmed it; null while it waits, and where an integration key did.
     * @param  ?Reference  $confirmedByIntegrationKey  The integration key that confirmed it, where a key did; null where a person did, and while it waits.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerExternalMethod $method,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $note,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerPayoutOrderState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $orderedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $orderedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $orderedByIntegrationKey,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $confirmedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $confirmedByIntegrationKey,
    ) {}

    /**
     * The answer for an order, as read.
     *
     * @param  PayoutOrderView  $view  The order with its people, its confirmation and where it stands.
     */
    public static function of(PayoutOrderView $view): self
    {
        $order = $view->order;

        return new self($order->publicId(), Reference::of($view->payer), new Money($order->amount, $order->currency), $order->method, $order->note, $view->state, $order->created_at, $view->payout?->created_at, $view->orderedBy, $view->orderedByIntegrationKey, $view->confirmedBy, $view->confirmedByIntegrationKey);
    }

    /** The person whose credit is paid out. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
