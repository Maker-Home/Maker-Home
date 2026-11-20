<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Permissions\GivenWithin;
use App\Models\Certifications\Certification;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\AreaLevels;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Notifications\NotificationsTestCase;

/**
 * The notice of a change to what a certification carries (docs/design.md PRM-7, CERT-1, NTF-5): a set made
 * through the part's own service announces its hook, and the notifications part's own listener, given that
 * hook, tells every system admin on every channel they have, the one who made it included, who changed
 * which certification and how many hold it now, and tells nobody else: neither a holder nor a bystander.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CertificationPermissionsNoticeTest extends NotificationsTestCase
{
    #[Group('slow')]
    public function test_a_set_tells_every_system_admin_and_nobody_else(): void
    {
        $this->transport();
        $admins = $this->app->make(SystemAdmins::class);
        $changer = $this->knownPerson('Changing Admin');
        $other = $this->knownPerson();
        $holder = $this->knownPerson();
        $bystander = $this->knownPerson();
        DB::transaction(static function () use ($admins, $changer, $other): void {
            $admins->make($changer);
            $admins->make($other);
        });
        $certification = $this->certificationHeldBy($holder);
        $before = count($this->hooks->announced);

        $set = new CertificationPermissionSet(new AreaLevels([...array_map(static fn (): Level => Level::None, array_flip(array_map(static fn (PermissionArea $area): string => $area->value, PermissionArea::cases()))), 'events' => Level::View]), [], GivenWithin::Everywhere);
        $this->assertInstanceOf(Certification::class, DB::transaction(fn (): Certification|Refusal => $this->app->make(CertificationPermissions::class)->set($certification, $set, ActedBy::person($changer))));
        $announced = array_slice($this->hooks->announced, $before);
        $this->assertCount(1, $announced);
        [$name, $about] = $announced[0] ?? [HookName::PersonMerged, []];
        $this->assertSame(HookName::CertificationPermissionsChanged, $name);
        $this->listen($this->hook($name, $about));

        foreach ([$changer, $other] as $admin) {
            $this->assertSame([CertificationNotices::PERMISSIONS_CHANGED], array_map(static fn (Message $message): string => (string) $message->notification_key, $this->messagesOf($admin)));
            $sent = $this->outbox->to($this->emailOf($admin));
            $this->assertCount(1, $sent);
            $this->assertStringContainsString("{$changer->display_name} changed {$certification->name}, which carries permissions. 1 people hold it now.", $sent[0]->text);
        }
        $this->assertSame([], $this->messagesOf($holder), 'A holder is not told.');
        $this->assertSame([], $this->messagesOf($bystander));
    }

    /**
     * A certification that carries nothing yet, granted to a person by hand.
     *
     * @param  Person  $holder  Who holds it.
     */
    private function certificationHeldBy(Person $holder): Certification
    {
        return DB::transaction(function () use ($holder): Certification {
            $made = $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.bin2hex(random_bytes(6)), '', null, null, 0, 0, [RenewalMethod::Grant], null, null, true));
            $locked = $this->app->make(Certifications::class)->inUseForUpdate($made->public_id) ?? throw new \LogicException('It was just made.');
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $locked, GrantMethod::Hand, ActedBy::system(), null));

            return $made;
        });
    }
}
