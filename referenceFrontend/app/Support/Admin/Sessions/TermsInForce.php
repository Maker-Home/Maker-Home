<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\EffectiveTerms;
use App\ApiClient\OrganizationSessionTerms;
use App\Support\Kit\TimeBefore;

/**
 * The terms for registering and canceling in force, as a record's answer gives them, `effectiveTerms`, or
 * the organization's, `sessionTerms` (EVT-7, EVT-44): what the group Registration and
 * cancellation (admin/shared/termsFields.blade.php) draws in a row the record does not state, and in every
 * row while it follows the organization's settings. No page reads a setting to draw them.
 */
final readonly class TermsInForce
{
    /**
     * @param  array<string, ?int>  $values  Each field's whole hours, which the answer gives in seconds, or percent, by the field's name ({@see TermsForm}); Switch pricing level null where no switching is allowed.
     * @param  bool  $keepsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee.
     */
    public function __construct(
        public array $values,
        public bool $keepsFee,
    ) {}

    /**
     * The terms an answer gives; null where it gives none.
     *
     * @param  EffectiveTerms|OrganizationSessionTerms|null  $terms  A record's terms in force, or the organization's.
     */
    public static function of(EffectiveTerms|OrganizationSessionTerms|null $terms): ?self
    {
        if ($terms === null) {
            return null;
        }

        return new self([
            TermsForm::CLOSES => TimeBefore::hoursOf($terms->registrationClosesSecondsBefore),
            TermsForm::CHANGE => $terms->pricingLevelChangeAllowed ? TimeBefore::hoursOf($terms->pricingLevelChangeSecondsBefore) : null,
            TermsForm::CANCEL => TimeBefore::hoursOf($terms->cancelSecondsBefore),
            TermsForm::FEE => $terms->cancellationFeePercent,
        ], $terms->keepsMaterialsFee);
    }
}
