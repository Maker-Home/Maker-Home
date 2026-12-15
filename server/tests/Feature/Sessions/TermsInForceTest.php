<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Support\SessionReviews\SessionReviewSettings;
use App\Support\Sessions\SessionTermsSettings;
use Carbon\CarbonImmutable;

/**
 * The terms in force (docs/design.md EVT-7, EVT-44, EVT-47, P6): every whole answer of a session and of a
 * program carries `effectiveTerms`, what the record states or the organization's setting where it states
 * none, worked out at each answer, and a class's carries `effectiveReviewsAsked`; so a change of a setting
 * changes the next answer of a record that follows it.
 */
final class TermsInForceTest extends SessionsTestCase
{
    public function test_a_session_and_a_program_that_state_no_terms_answer_the_settings_and_a_change_of_a_setting_changes_the_next_answer(): void
    {
        [, $as] = $this->admin();
        $this->setTerms(cancel: 48, fee: 30, closes: 2, change: 6, keeps: true, reviews: false);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id]);
        // The sample session is made with terms of its own; this one states none.
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['cancelHoursBefore' => null, 'cancellationFeePercent' => null, 'registrationClosesHoursBefore' => null], $as)->assertStatus(200);
        $settings = ['registrationClosesHoursBefore' => 2, 'pricingLevelChangeAllowed' => true, 'cancelHoursBefore' => 48, 'cancellationFeePercent' => 30, 'keepsMaterialsFee' => true, 'pricingLevelChangeHoursBefore' => 6];

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$settings, false], [self::withoutMoments((array) $read->json('effectiveTerms')), $read->json('effectiveReviewsAsked')]);
        $this->assertSame(CarbonImmutable::instance($this->at(5))->subHours(48)->format('Y-m-d\TH:i:s\Z'), $read->json('effectiveTerms.fullRefundUntil'), 'A session\'s terms give the moment its deadline falls on.');
        $this->assertArrayNotHasKey('cancelHoursBefore', (array) $read->json(), 'The session states none of its own.');
        $read = $this->callOperation('GET', '/api/v1/programs/'.$program->id, headers: $as)->assertStatus(200);
        $this->assertSame([$settings, false], [$read->json('effectiveTerms'), $read->json('effectiveReviewsAsked')]);

        $this->setTerms(cancel: 12, fee: 30, closes: 2, change: SessionTermsSettings::NO_PRICING_LEVEL_CHANGE, keeps: false, reviews: true);
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([['registrationClosesHoursBefore' => 2, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 12, 'cancellationFeePercent' => 30, 'keepsMaterialsFee' => false], true], self::withoutTags([self::withoutMoments((array) $read->json('effectiveTerms')), $read->json('effectiveReviewsAsked')]));
    }

    public function test_a_session_and_a_program_that_state_their_own_terms_answer_their_own(): void
    {
        [, $as] = $this->admin();
        $this->setTerms(cancel: 48, fee: 30, closes: 2, change: 6, keeps: true, reviews: false);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['cancelHoursBefore' => 72, 'cancellationFeePercent' => 25, 'registrationClosesHoursBefore' => 5, 'pricingLevelChangeHoursBefore' => 10, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], $as)->assertStatus(200)
            ->assertJsonPath('effectiveTerms', ['registrationClosesHoursBefore' => 5, 'pricingLevelChangeAllowed' => true, 'cancelHoursBefore' => 72, 'cancellationFeePercent' => 25, 'keepsMaterialsFee' => false, 'pricingLevelChangeHoursBefore' => 10])
            ->assertJsonPath('effectiveReviewsAsked', true);
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['cancelHoursBefore' => 36], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([['registrationClosesHoursBefore' => 5, 'pricingLevelChangeAllowed' => true, 'cancelHoursBefore' => 36, 'cancellationFeePercent' => 25, 'keepsMaterialsFee' => false, 'pricingLevelChangeHoursBefore' => 10], true], self::withoutTags([self::withoutMoments((array) $read->json('effectiveTerms')), $read->json('effectiveReviewsAsked')]));
    }

    /**
     * A session's terms in force without the two moments they fall on, which a program's leave out.
     *
     * @param  array<array-key, mixed>  $terms  The answer's `effectiveTerms`.
     * @return array<array-key, mixed>
     */
    private static function withoutMoments(array $terms): array
    {
        return array_diff_key($terms, array_flip(['fullRefundUntil', 'registrationClosesAt']));
    }

    /**
     * Set the organization's terms and whether its classes ask for reviews.
     *
     * @param  int  $cancel  The hours of the full refund.
     * @param  int  $fee  The cancellation fee after them, in percent.
     * @param  int  $closes  The hours before the start at which registration closes.
     * @param  int  $change  The hours before the start until which a person changes their pricing level; -1 for none.
     * @param  bool  $keeps  Whether a cancel after the deadline keeps the materials fee.
     * @param  bool  $reviews  Whether a class asks for reviews.
     */
    private function setTerms(int $cancel, int $fee, int $closes, int $change, bool $keeps, bool $reviews): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, $cancel);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, $fee);
        $this->settings->set(SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE, $closes);
        $this->settings->set(SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE, $change);
        $this->settings->set(SessionTermsSettings::KEEPS_MATERIALS_FEE, $keeps);
        $this->settings->set(SessionReviewSettings::ASKED, $reviews);
    }
}
