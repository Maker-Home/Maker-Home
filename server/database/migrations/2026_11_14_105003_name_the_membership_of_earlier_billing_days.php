<?php

/*
 * A billing day written before rows named their membership names the membership it was written for, where
 * its account has exactly one membership billed here or handed over that it could be (docs/design.md
 * PAY-29, PAY-33, PAY-44). A row that names nobody matches no membership, so a begin of the account's one
 * membership wrote a second day and moved the account's day. A row of an account with several memberships,
 * or none, is left naming nobody, and a begin then answers the account's newest row. Each row is changed
 * through the billing part's own path and audited as the system's doing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Services\Billing\BillingDays;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:nameEarlierBillingDays';

    /**
     * Name the membership of each earlier row that can have only one.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): int => app(BillingDays::class)->nameEarlierRows());
    }
};
