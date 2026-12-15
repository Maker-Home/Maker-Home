<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\HolderOfCertificationMoment;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Notifications\WordingRenderer;
use App\Support\PublicIdGenerator;

/**
 * The warnings that a certification expires say what stops with it (docs/design.md CERT-8, PRM-3): the
 * notice that it expires soon says what the holder will also lose, and the notice that it has expired what
 * they have also lost, the permissions it carries one to a line in the catalogue's order, each by its summary; a certification that
 * carries nothing adds nothing; and a wording an admin has edited without the parameter still works. The
 * clock is stopped at the start of each test.
 */
final class CertificationCarriesNoticeTest extends CertificationSourcesTestCase
{
    public function test_the_expiring_and_the_expired_notices_say_which_permissions_stop_and_one_that_carries_nothing_adds_nothing(): void
    {
        $start = now()->toImmutable();
        $holder = $this->people->person();
        // The certification carries these six and nothing else.
        $carrying = $this->carrying([Permission::AccessPresenceView, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::AccessBadgeEnrollmentDelete, Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit], validityDays: self::VALIDITY_DAYS);
        $nothing = $this->carrying([], validityDays: self::VALIDITY_DAYS);
        $carried = $this->grantTo($holder, $carrying);
        $plain = $this->grantTo($holder, $nothing);
        $expiring = $this->entry(CertificationNotices::EXPIRING);
        $expired = $this->entry(CertificationNotices::EXPIRED);

        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $soon = $this->targetOf($expiring, HookName::CertificationExpiring, $holder, $carried);
        $this->assertSame("\nWhen it expires you also lose:\nRevoke a phone enrolled for a badge\nSee who is in the building\nReinstate a person\nSuspend a person\nClear a session's own pay arrangement\nSet what instructors are paid\n", $soon['carries'], 'One to a line in the catalogue\'s order, each by its short words for a member.');
        $this->assertSame('', $this->targetOf($expiring, HookName::CertificationExpiring, $holder, $plain)['carries']);
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + 1));
        $this->assertSame("\nYou have also lost:\nRevoke a phone enrolled for a badge\nSee who is in the building\nReinstate a person\nSuspend a person\nClear a session's own pay arrangement\nSet what instructors are paid\n", $this->targetOf($expired, HookName::CertificationExpired, $holder, $carried)['carries']);
        $after = $this->targetOf($expired, HookName::CertificationExpired, $holder, $plain);
        $this->assertSame('', $after['carries']);

        $renderer = $this->app->make(WordingRenderer::class);
        foreach ([$expiring, $expired] as $entry) {
            foreach ($entry->defaults as $wording) {
                $this->assertStringEndsWith('{carries} {roles}', $wording->body, 'The two parameters end each default wording.');
            }
        }
        $this->assertStringEndsWith("\nYou have also lost:\nRevoke a phone enrolled for a badge\nSee who is in the building\nReinstate a person\nSuspend a person\nClear a session's own pay arrangement\nSet what instructors are paid", $renderer->render($expired->defaults[0], $this->targetOf($expired, HookName::CertificationExpired, $holder, $carried))->text);
        $this->assertStringEndsWith('Ask an admin how to renew it.', $renderer->render($expired->defaults[0], $after)->text, 'Nothing is left behind where it carries nothing.');
        $edited = Wording::long('Your {certification} has expired', 'Hello {name}. Renew {certification} by {renewBy}.');
        $this->assertSame('Hello '.$after['name'].'. Renew '.$nothing->name.' by '.$after['renewBy'].'.', $renderer->render($edited, $after)->text, 'A wording edited without it still works.');
    }

    /**
     * A notice of the certifications part, from the catalogue.
     *
     * @param  string  $key  Its key.
     */
    private function entry(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);

        return $entry;
    }

    /**
     * The values the one holder a moment's hook names is told, as the hook would name them now.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  HookName  $name  The hook.
     * @param  Person  $holder  The holder.
     * @param  CertificationHolding  $holding  The holding.
     * @return array<string, string>
     */
    private function targetOf(NotificationEntry $entry, HookName $name, Person $holder, CertificationHolding $holding): array
    {
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderByDesc('id')->firstOrFail();
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), $name, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $holder->public_id, 'certificationHoldingId' => $holding->public_id, 'certificationGrantId' => $grant->public_id], [], [], null, null, null);
        $targets = $this->app->make(HolderOfCertificationMoment::class)->getTargets($entry, $hook);
        $this->assertCount(1, $targets);

        return $targets[0]->parameters;
    }
}
