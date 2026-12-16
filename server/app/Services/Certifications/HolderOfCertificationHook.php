<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Http\Resources\Documents\DocumentSummary;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Notifications\NoticeValues;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The holder a hook of the certifications part is about, as its `personId` names them (docs/design.md
 * CERT-4, CERT-9, NTF-1), with the certification's name and how long it is valid, read as the holding
 * named stands now. Nobody is told about a person who no longer stands, or a holding no longer there. The notice
 * of a grant names, one line each, the documents the certification carries that the holder reads, each with a link
 * to it on the frontend, and nothing where it carries none (CNT-7).
 */
final readonly class HolderOfCertificationHook implements NotificationReceivers
{
    /** The parameter that names the certification. */
    public const string CERTIFICATION = 'certification';

    /** The parameter that says, as a sentence, until when it is valid. */
    public const string VALID_UNTIL = 'validUntil';

    /** The parameter that names, one line each, the documents a granted certification carries. */
    public const string DOCUMENTS = 'documents';

    /** The path of a document's page on the frontend, before its id. */
    private const string DOCUMENT_PAGE_PATH = FrontendPaths::PORTAL_DOCUMENT;

    /**
     * @param  PersonRepository  $people  Finds the holder.
     * @param  CertificationHoldings  $holdings  Finds the holding and where it stands.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  AttachedDocumentResources  $documents  The documents a certification carries that the holder reads.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private PersonRepository $people,
        private CertificationHoldings $holdings,
        private NoticeValues $values,
        private AttachedDocumentResources $documents,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The holder, with the certification's name and how long it is valid.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no person or no holding.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $personId = $hook->ids['personId'] ?? throw new \LogicException("The hook {$hook->name->value} names no person, so the notification {$entry->key} has nobody to tell.");
        $holdingId = $hook->ids['certificationHoldingId'] ?? throw new \LogicException("The hook {$hook->name->value} names no holding.");
        $person = $this->people->find($personId);
        $holding = $this->holdings->record($holdingId);
        if ($person === null || ! $holding instanceof CertificationHolding) {
            return [];
        }
        $last = $this->holdings->lastGrants([$holding])[$holding->id] ?? null;
        $until = $last === null ? null : $this->holdings->getStatus($holding, $holding->certification, $last, $this->holdings->today())->validUntil;

        return [new NotificationTarget(Recipient::person($person), [
            ...$this->values->of($person, $hook),
            self::CERTIFICATION => $holding->certification->name,
            self::VALID_UNTIL => $until === null ? 'It does not expire.' : "It is valid until {$until}.",
            self::DOCUMENTS => $entry->key === CertificationNotices::GRANTED ? $this->documentLines($holding->certification_id, $person) : '',
        ])];
    }

    /**
     * The documents a certification carries that the holder reads, one line each, "{title}: {link}", the link the
     * document's page on the frontend; empty where there are none.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  Person  $person  The holder.
     */
    private function documentLines(int $certificationKey, Person $person): string
    {
        $frontend = FrontendLinks::of($this->frontendHome);

        return implode("\n", array_map(static fn (DocumentSummary $document): string => $document->title.': '.$frontend->to(self::DOCUMENT_PAGE_PATH.$document->id->value), $this->documents->ofCertificationFor($certificationKey, $person)));
    }
}
