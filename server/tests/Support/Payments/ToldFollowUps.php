<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Enums\Payments\PaymentsChargeState;

/**
 * What a charge's follow-up was told, for a test that registers one: where each charge stood each time
 * its follow-up was told, by the charge's id, so a charge another test left behind is told apart.
 */
final class ToldFollowUps
{
    /** @var array<string, list<PaymentsChargeState>> Each charge's states as told, by its public id. */
    public array $calls = [];
}
