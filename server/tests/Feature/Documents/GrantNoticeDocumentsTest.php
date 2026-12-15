<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\HookName;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\HolderOfCertificationHook;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\PeopleSets\PeopleSetChoice;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The notice of a grant names its certification's documents (docs/design.md CNT-7, CERT-4): one line for each
 * the certification carries that the holder reads, in its order, "{title}: {link}", the link the document's page
 * in the portal; nothing where it carries none, and nothing of a document the holder may not read.
 */
final class GrantNoticeDocumentsTest extends AttachedDocumentsTestCase
{
    public function test_the_grant_s_notice_has_a_line_for_each_document_the_holder_reads_and_none_where_there_are_none(): void
    {
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org/');
        $certification = $this->certificationIn(null);
        $bare = $this->certificationIn(null);
        $forHolders = $this->procedure(self::holdersOf($certification));
        $forRole = $this->procedure(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        $forEveryone = $this->procedure();
        $this->carriedBy($certification, [$forHolders, $forRole, $forEveryone]);
        $person = $this->people->person();
        $this->grantNow($person, $certification);
        $this->grantNow($person, $bare);
        $granted = $this->app->make(NotificationCatalogue::class)->find(CertificationNotices::GRANTED);
        $this->assertInstanceOf(NotificationEntry::class, $granted);
        $receivers = $this->app->make(HolderOfCertificationHook::class);

        $lines = $receivers->getTargets($granted, $this->hook($person, $this->holdingOf($person, $certification->id)))[0]->parameters[HolderOfCertificationHook::DOCUMENTS];
        $none = $receivers->getTargets($granted, $this->hook($person, $this->holdingOf($person, $bare->id)))[0]->parameters[HolderOfCertificationHook::DOCUMENTS];

        $this->assertSame(implode("\n", [
            $this->current($forHolders)->title.': https://members.example.org/portal/documents/'.$forHolders->public_id,
            $this->current($forEveryone)->title.': https://members.example.org/portal/documents/'.$forEveryone->public_id,
        ]), $lines);
        $this->assertSame('', $none);
        $this->assertStringContainsString('{documents}', $granted->defaults[0]->body);
    }

    /**
     * The public id of a person's holding of a certification.
     *
     * @param  Person  $person  The holder.
     * @param  int  $certificationKey  The certification's row key.
     */
    private function holdingOf(Person $person, int $certificationKey): string
    {
        return (string) $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certificationKey)->value('public_id');
    }

    /**
     * The hook of a grant, as the outbox hands it to a listener.
     *
     * @param  Person  $person  The holder.
     * @param  string  $holdingId  The holding's id.
     */
    private function hook(Person $person, string $holdingId): HookAnnouncement
    {
        return new HookAnnouncement($this->ids->next(), HookName::CertificationGranted, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $person->public_id, 'certificationHoldingId' => $holdingId], [], [], null, null, null);
    }
}
