<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Ledger\PayerBalance;
use App\Support\PublicId;

/**
 * Where a person's account stands, as the API gives it (docs/design.md PAY-5, PAY-32, PAY-41, P6): what
 * they owe, how much of it is overdue, and what they have in credit, each added up from the ledger's rows
 * when it is read. Every field is their money (D187), and the person is named whole, by id and name, so it
 * is given only to a caller who may see both (R129).
 */
final readonly class LedgerBalance implements PersonRecordAnswer
{
    /**
     * @param  PersonSummary  $person  The person, named whole.
     * @param  Money  $owed  What they owe on every invoice to them.
     * @param  Money  $overdue  What of that is past its due day.
     * @param  Money  $inCredit  What they have in credit, spent against what they owe or paid out by an admin.
     * @param  Money  $awaitingDecision  Credit held for the treasurer's decision, which is not spent until then.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $owed,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $overdue,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $inCredit,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $awaitingDecision,
    ) {}

    /**
     * The answer for a person's balance.
     *
     * @param  Person  $person  The person.
     * @param  PayerBalance  $balance  Their balance.
     */
    public static function of(Person $person, PayerBalance $balance): self
    {
        return new self(PersonSummary::of($person), Money::of($balance->owed), Money::of($balance->overdue), Money::of($balance->inCredit), Money::of($balance->awaitingDecision));
    }

    /**
     * The person.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
