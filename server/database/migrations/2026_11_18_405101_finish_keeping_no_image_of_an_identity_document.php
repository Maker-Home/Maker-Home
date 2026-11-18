<?php

/*
 * What the removal of an identity document's image left behind (docs/design.md MEM-18). The hook of an
 * opening was taken out of each webhook subscription's list, so a subscription that chose it alone was left
 * choosing nothing, which no admin can save. Each such subscription that still holds is removed, as the
 * system's doing and as an admin's removal does: its signing secret is erased and the removal announced.
 * The answer of recordIdentityCheck lost whether a check had an image, so the answers kept for a repeat of
 * it, which hold the shape of before, are forgotten. A database with neither changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noIdentityDocumentImage';

    /** The operation whose kept answers hold the shape of before. */
    private const string KEPT_ANSWERS = 'recordIdentityCheck';

    /**
     * Remove each subscription left choosing no hook, and forget the kept answers of a check's record.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $subscriptions = app(WebhookSubscriptions::class);
            foreach ((new WebhookSubscription)->newQuery()->whereNull('removed_at')->orderBy('id')->get() as $subscription) {
                if ($subscription->hooks === []) {
                    $subscriptions->remove($subscription);
                }
            }
        });
        DB::table('idempotency_keys')->where('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
