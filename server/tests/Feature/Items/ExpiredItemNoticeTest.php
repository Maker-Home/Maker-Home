<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\PlanTerm;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Items\RecurringItemNotices;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * Admins are told when a holding of an extra item expires (docs/design.md SVC-6, NTF-5, R211): the hook
 * `item.expired` tells every holder of the membership's starting role, found by its key, once for the
 * hook, naming the holder and the holding with its unit; and that role is never retired, so no change of
 * roles silences it.
 */
final class ExpiredItemNoticeTest extends NotificationsTestCase
{
    public function test_the_membership_role_is_told_once_naming_the_holder_and_the_unit(): void
    {
        $this->transport();
        $admin = $this->knownPerson();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($admin, $this->membershipRole(), null, null));
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(currency: $this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_CURRENCY));
        $unit = $items->unit($item, 'T-'.bin2hex(random_bytes(2)));
        $holder = $this->people->person(name: 'Sample Holder');
        $holding = $this->app->make(RecurringItemFixture::class)->brought($holder, $items->term($item, PlanTerm::Yearly), $unit, -20);
        $hook = $this->hook(HookName::RecurringItemExpired, ['recurringItemId' => $holding->public_id, 'itemId' => $item->public_id, 'personId' => $holder->public_id]);

        $this->listen($hook);
        $this->listen($hook);

        $told = array_values(array_filter($this->messagesOf($admin), static fn (object $message): bool => $message->notification_key === RecurringItemNotices::EXPIRED_FOR_ADMINS));
        $this->assertCount(1, $told, 'The role is told once for the hook.');
        $text = $this->outbox->to($this->emailOf($admin))[0]->text;
        $this->assertStringContainsString('Sample Holder', $text);
        $this->assertStringContainsString('unit '.$unit->number.' ('.$holding->public_id.')', $text);
        $this->assertSame([], array_filter($this->messagesOf($holder), static fn (object $message): bool => $message->notification_key === RecurringItemNotices::EXPIRED_FOR_ADMINS));
    }

    public function test_the_membership_role_is_never_retired_since_notices_go_to_it(): void
    {
        $refused = DB::transaction(fn (): true|Refusal => $this->app->make(RoleService::class)->retire($this->membershipRole(), null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NoticesGoToRole, $refused->code);
        $this->assertContains('Membership', StartingRoles::TOLD);
    }

    /**
     * The membership's starting role, found by its key.
     */
    private function membershipRole(): Role
    {
        return (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf('Membership'))->whereNull('retired_at')->firstOrFail();
    }
}
