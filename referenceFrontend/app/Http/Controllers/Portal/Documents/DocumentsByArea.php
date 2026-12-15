<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Documents;

use App\ApiClient\CertificationHolding;
use App\ApiClient\Document;
use App\ApiClient\DocumentSummary;
use App\ApiClient\ProgramLink;
use App\ApiClient\Reference;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\ApiClient\SessionLink;
use App\Services\Sessions\SessionDocumentsToSign;
use App\Support\Admin\CertificationWords;

/**
 * The Documents and links page's one list, grouped by area (docs/design.md POR-15, CNT-2, CNT-7, EVT-11), from
 * the three answers the page reads and nothing else:
 *
 * - A menu document the person is in the audience of (`yours.inAudience`) goes in the organization's group. One
 *   they are not in the audience of is left out, whatever they may read.
 * - A document a held certification carries goes in the certification's area, or the organization's group for a
 *   certification of none.
 * - A program's documents, its links and a session's links, from a registration not canceled, go in the first of
 *   the session's `areas`, or the organization's group for a session held at none.
 *
 * The groups are the organization's first, headed as the admin's list of certifications heads it, then each area
 * by its name; an area is drawn only where it has rows. A document reached two ways is drawn once, in the first
 * group it falls in; a link is one by its address. Under a heading the documents come by title, then the links by
 * title. A search term narrows every group to what has it in its title, without regard to case. Nothing is
 * counted or decided here that the server did not answer.
 */
final readonly class DocumentsByArea
{
    /** The key of the organization's own group, which no area's id is. */
    private const string ORGANIZATION = '';

    /**
     * @param  SessionDocumentsToSign  $toSign  The page that signs each document still to sign.
     */
    public function __construct(private SessionDocumentsToSign $toSign) {}

    /**
     * The groups of the page, narrowed by a term where one is given.
     *
     * @param  list<Document>  $menu  The documents in the menu, as the server listed them.
     * @param  list<CertificationHolding>  $holdings  The person's holdings, as the server listed them.
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     * @param  string  $term  What to narrow to; empty for everything.
     * @return list<array{id: string, heading: string, documents: list<Document|DocumentSummary>, links: list<ProgramLink|SessionLink>}>
     */
    public function groups(array $menu, array $holdings, array $registrations, string $term): array
    {
        $headings = [self::ORGANIZATION => CertificationWords::WHOLE_ORGANIZATION];
        /** @var array<string, array<string, Document|DocumentSummary>> $documents */
        $documents = [];
        /** @var array<string, array<string, ProgramLink|SessionLink>> $links */
        $links = [];
        $place = static function (?Reference $area) use (&$headings): string {
            if ($area === null) {
                return self::ORGANIZATION;
            }
            $headings[$area->id] ??= $area->name;

            return $area->id;
        };
        foreach ($menu as $document) {
            if ($document->yours->inAudience) {
                $documents[self::ORGANIZATION][$document->id] ??= $document;
            }
        }
        foreach ($holdings as $holding) {
            $key = $place($holding->area);
            foreach ($holding->documents as $document) {
                $documents[$key][$document->id] ??= $document;
            }
        }
        foreach (self::taken($registrations) as $registration) {
            $key = $place($registration->areas[0] ?? null);
            foreach ($registration->documents ?? [] as $document) {
                $documents[$key][$document->id] ??= $document;
            }
            foreach ([...$registration->programLinks ?? [], ...$registration->links ?? []] as $link) {
                $links[$key][$link->url] ??= $link;
            }
        }
        $order = array_map(strval(...), array_keys($headings));
        usort($order, static fn (string $one, string $other): int => [$one !== self::ORGANIZATION, mb_strtolower($headings[$one] ?? '')] <=> [$other !== self::ORGANIZATION, mb_strtolower($headings[$other] ?? '')]);

        $drawn = [];
        $seenDocuments = [];
        $seenLinks = [];
        foreach ($order as $key) {
            $kept = [];
            foreach ($documents[$key] ?? [] as $id => $document) {
                if (! isset($seenDocuments[$id]) && self::has($document->title, $term)) {
                    $kept[] = $document;
                }
                $seenDocuments[$id] = true;
            }
            $keptLinks = [];
            foreach ($links[$key] ?? [] as $url => $link) {
                if (! isset($seenLinks[$url]) && self::has($link->title, $term)) {
                    $keptLinks[] = $link;
                }
                $seenLinks[$url] = true;
            }
            usort($kept, static fn (Document|DocumentSummary $one, Document|DocumentSummary $other): int => strnatcasecmp($one->title, $other->title));
            usort($keptLinks, static fn (ProgramLink|SessionLink $one, ProgramLink|SessionLink $other): int => strnatcasecmp($one->title, $other->title));
            if ($kept !== [] || $keptLinks !== []) {
                $drawn[] = ['id' => $key, 'heading' => $headings[$key] ?? '', 'documents' => $kept, 'links' => $keptLinks];
            }
        }

        return $drawn;
    }

    /**
     * How many items the groups hold before any term narrows them: what decides whether the page offers its search.
     *
     * @param  list<Document>  $menu  The documents in the menu, as the server listed them.
     * @param  list<CertificationHolding>  $holdings  The person's holdings, as the server listed them.
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     */
    public function count(array $menu, array $holdings, array $registrations): int
    {
        $count = 0;
        foreach ($this->groups($menu, $holdings, $registrations, '') as $group) {
            $count += count($group['documents']) + count($group['links']);
        }

        return $count;
    }

    /**
     * What the registrations not canceled name as still the person's to sign, each document once, with the page
     * that signs it, as `portal.documents.carried` takes them.
     *
     * @param  list<Registration>  $registrations  The person's registrations, as the server listed them.
     * @return list<array{documentId: string, href: string}>
     */
    public function toSign(array $registrations): array
    {
        $signs = [];
        foreach (self::taken($registrations) as $registration) {
            $pages = $this->toSign->ofRegistration($registration, null);
            foreach ($registration->toSign ?? [] as $index => $sign) {
                if (isset($pages[$index])) {
                    $signs[$sign->documentId] ??= ['documentId' => $sign->documentId, 'href' => $pages[$index]['href']];
                }
            }
        }

        return array_values($signs);
    }

    /**
     * Whether a title has the term in it, without regard to case; every title has the empty term.
     *
     * @param  string  $title  The title.
     * @param  string  $term  The term.
     */
    public static function has(string $title, string $term): bool
    {
        return $term === '' || mb_stripos($title, $term) !== false;
    }

    /**
     * The registrations the person took: those not canceled, in the server's order.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<Registration>
     */
    private static function taken(array $registrations): array
    {
        return array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->state !== RegistrationState::Canceled));
    }
}
