<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentMethodType;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Payments\SavedMethodView;
use App\Support\PublicId;

/**
 * A person's saved payment method, as the API gives it (PAY-3, PAY-20, PAY-32, INT-13): the
 * plugin of the payment company that keeps it, by its id and its name, and the hints that company gave, and whether it expires before the next renewal it would
 * pay. Never its token, and never more of a card than its brand, its last four digits and when it
 * expires (PAY-1). Every field is the person's money (PRM-15).
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'type' => 'card', 'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 8, 'expiryYear' => 2032, 'savedAt' => '2030-05-04T18:30:00Z', 'expiresBeforeNextRenewal' => false])]
final readonly class PaymentsSavedMethod implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The method's id.
     * @param  PublicId  $personId  Whose it is.
     * @param  Reference  $plugin  The plugin of the payment company that keeps it.
     * @param  PaymentMethodType  $type  What it draws on.
     * @param  ?string  $brand  Its brand as the payment company names it; null where it gave none.
     * @param  ?string  $lastFour  The last four digits of its number; null where the payment company gave none.
     * @param  ?int  $expiryMonth  The month it expires, 1 to 12; null for one that does not.
     * @param  ?int  $expiryYear  The year it expires; null for one that does not.
     * @param  \DateTimeInterface  $savedAt  When it became the saved one.
     * @param  bool  $expiresBeforeNextRenewal  Whether it expires before the next day a membership the person pays for here renews; false where none renews.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[References('plugin')] public Reference $plugin,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentMethodType $type,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $brand,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $lastFour,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?int $expiryMonth,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?int $expiryYear,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $savedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public bool $expiresBeforeNextRenewal,
    ) {}

    /**
     * The answer for a saved method as read.
     *
     * @param  SavedMethodView  $view  The method with whose it is and whether it expires.
     */
    public static function of(SavedMethodView $view): self
    {
        $method = $view->method;

        return new self(
            $method->publicId(),
            $view->personId,
            Reference::byId($view->pluginId, $view->pluginName),
            $method->type,
            $method->brand,
            $method->last_four,
            $method->expiry_month,
            $method->expiry_year,
            $method->saved_at ?? $method->created_at,
            $view->expiresBeforeNextRenewal,
        );
    }

    /** The person whose it is. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
