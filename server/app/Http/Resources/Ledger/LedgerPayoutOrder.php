<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPayoutOrderState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\Ledger\PayoutOrderView;
use App\Support\PublicId;

/**
 * An order to pay a person's credit out to them outside the system, as the API gives it (docs/design.md
 * PAY-41): the amount, how it is paid, the note, and where it stands: confirmed, waiting, or lapsed once
 * it has waited too long, worked out when it is read. The credit is spent when it is confirmed, and not
 * before. Every field is the payer's money (D187), and who ordered and who confirmed
 * it are the admin class (SEC-10). The payer is named whole, by id and name, so it is given only to a
 * caller who may see both (R129).
 */
final readonly class LedgerPayoutOrder implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The order's id.
     * @param  PersonSummary  $payer  The person whose credit is paid out, named whole.
     * @param  Money  $amount  How much.
     * @param  LedgerOutsideMethod  $method  How it is paid.
     * @param  ?string  $note  The note; null for none.
     * @param  LedgerPayoutOrderState  $state  Where it stands now.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?\DateTimeInterface  $confirmedAt  When it was confirmed as made; null while it waits.
     * @param  ?PublicId  $orderedByPersonId  The admin who ordered it; null where an integration key did.
     * @param  ?PublicId  $orderedByIntegrationKeyId  The integration key that ordered it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     * @param  ?PublicId  $confirmedByPersonId  The admin who confirmed it; null while it waits, and where an integration key did.
     * @param  ?PublicId  $confirmedByIntegrationKeyId  The integration key that confirmed it, where a key did; null where a person did, and while it waits. Given only to a caller who may see integration keys.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public PersonSummary $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerOutsideMethod $method,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $note,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerPayoutOrderState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $orderedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $orderedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $orderedByIntegrationKeyId,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $confirmedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $confirmedByIntegrationKeyId,
    ) {}

    /**
     * The answer for an order, as read.
     *
     * @param  PayoutOrderView  $view  The order with its people, its confirmation and where it stands.
     */
    public static function of(PayoutOrderView $view): self
    {
        $order = $view->order;

        return new self($order->publicId(), PersonSummary::of($view->payer), new Money($order->amount, $order->currency), $order->method, $order->note, $view->state, $order->created_at, $view->payout?->created_at, $view->orderedBy, $view->orderedByIntegrationKey, $view->confirmedBy, $view->confirmedByIntegrationKey);
    }

    /**
     * The person whose credit is paid out.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->payer->id;
    }
}
