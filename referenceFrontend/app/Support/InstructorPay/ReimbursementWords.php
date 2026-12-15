<?php

declare(strict_types=1);

namespace App\Support\InstructorPay;

use App\ApiClient\ReimbursementMethod;
use App\ApiClient\ReimbursementRequest;
use App\ApiClient\ReimbursementRequestState;
use App\Enums\Tone;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Words;

/**
 * What a page says of a reimbursement request (docs/design.md PAY-74 to PAY-78): where it stands in a word, and
 * its amount, the amount approved beside it where that differs from what was asked. Nothing here works anything out
 * beyond the words.
 */
final class ReimbursementWords
{
    /**
     * Where a request stands, in a word.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public static function state(ReimbursementRequest $request): string
    {
        return match ($request->state) {
            ReimbursementRequestState::Waiting => 'Waiting',
            ReimbursementRequestState::Approved => 'Approved',
            ReimbursementRequestState::Declined => 'Declined',
            ReimbursementRequestState::Withdrawn => 'Withdrawn',
            ReimbursementRequestState::Voided => 'Voided',
            default => Words::of($request->state),
        };
    }

    /**
     * The tone a request's state is drawn in: waiting as a warning, approved as a success, declined as a
     * danger, and withdrawn or voided as neutral.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public static function tone(ReimbursementRequest $request): Tone
    {
        return match ($request->state) {
            ReimbursementRequestState::Waiting => Tone::Warning,
            ReimbursementRequestState::Approved => Tone::Success,
            ReimbursementRequestState::Declined => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * What was asked, and what was approved where it differs.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public static function amount(ReimbursementRequest $request): string
    {
        $asked = MoneyAmount::shown($request->amount->amount, $request->amount->currency);
        $approved = $request->approvedAmount;
        if ($approved === null || $approved->amount === $request->amount->amount) {
            return $asked;
        }

        return $asked.', '.MoneyAmount::shown($approved->amount, $approved->currency).' approved';
    }

    /**
     * The way a request is paid back, as approved once it is approved and as asked before.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public static function method(ReimbursementRequest $request): string
    {
        return match ($request->method) {
            ReimbursementMethod::PaidOut => 'Paid out',
            ReimbursementMethod::Credit => 'Credit',
            default => Words::of($request->method),
        };
    }

    /**
     * What a request is for, with the class it names where it names one, for a line about it.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public static function about(ReimbursementRequest $request): string
    {
        return $request->session === null ? $request->description : $request->description.', '.$request->session->name;
    }
}
