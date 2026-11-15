<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\PublicId;
use App\Support\Recovery\RecoveryCaseLineView;
use App\Support\Recovery\RecoveryCaseView;

/**
 * A case of a failed payment, as the API gives it (docs/design.md PAY-21, PAY-22, PAY-24, PAY-26): what
 * it is for, why it opened, where it stands now, what it still owes and on which lines, the charges that
 * tried to pay them, and the day its next retry is due. Where it stands is worked out when it is read. A
 * client shows a banner while one is open, and the page its link opens pays the invoices it names. Every
 * field is the payer's money (D187), the payer is named whole, and the admin's reason for a hold or a
 * closing is kept from it.
 */
final readonly class RecoveryCaseDetail implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The case's id.
     * @param  PersonSummary  $payer  Who pays for the thing.
     * @param  InvoiceLineKind  $kind  The kind of the thing's lines.
     * @param  PublicId  $forId  The thing: the membership, the holding, the donation.
     * @param  RecoveryCause  $cause  Why it opened, which picks what is done.
     * @param  RecoveryCaseStanding  $standing  Where it stands now.
     * @param  \DateTimeInterface  $openedAt  When it opened.
     * @param  Money  $owed  What its lines still owe together.
     * @param  list<RecoveryCaseLine>  $lines  Its lines, in the order they were added.
     * @param  list<RecoveryCaseCharge>  $charges  The charge that failed and every charge since that pays its lines, the oldest first.
     * @param  ?string  $nextRetryOn  The day its next retry is due, in the organization's time zone; null where none is to come.
     * @param  bool  $held  Whether an admin holds its messages, for a hardship.
     * @param  ?\DateTimeInterface  $closedAt  When an admin closed it; null where none did.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PersonSummary $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public InvoiceLineKind $kind,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $forId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public RecoveryCause $cause,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public RecoveryCaseStanding $standing,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $openedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $owed,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $lines,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $charges,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $nextRetryOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $held,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $closedAt,
    ) {}

    /**
     * The answer for a case as read.
     *
     * @param  RecoveryCaseView  $view  The case as it stands.
     *
     * @throws \LogicException For a thing whose id is not a public id, which a case never names.
     */
    public static function of(RecoveryCaseView $view): self
    {
        $case = $view->case;
        $forId = PublicId::fromText($case->for_record);
        if (! $forId instanceof PublicId) {
            throw new \LogicException('A case is for a thing with a public id.');
        }

        return new self(
            $case->publicId(),
            PersonSummary::of($view->payer),
            $case->kind,
            $forId,
            $case->cause,
            $view->standing,
            $case->opened_at,
            new Money($view->owed(), $view->currency),
            array_map(static fn (RecoveryCaseLineView $line): RecoveryCaseLine => RecoveryCaseLine::of($line, $view->currency), $view->lines),
            array_map(RecoveryCaseCharge::of(...), $view->charges),
            $view->nextRetryOn,
            $view->hold !== null,
            $view->closure?->closed_at,
        );
    }

    /**
     * The person whose money it is.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->payer->id;
    }
}
