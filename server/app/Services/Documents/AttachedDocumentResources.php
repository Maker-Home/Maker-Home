<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Http\Resources\Documents\DocumentSummary;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\PeopleSets\PeopleSets;
use Psr\Clock\ClockInterface;

/**
 * The documents a program and a certification carry, as other records' answers name them (docs/design.md CNT-7):
 * each by its id, its title, whether it must be signed and a link's web address where the caller may read it, in
 * the record's order. What a caller is given, by a
 * program, a certification, a class, a registration, a holding or a notice, is only what they may read, asked once
 * for each audience among them (CNT-2, POR-18); whoever sets a program's or a certification's list is given it whole. Each is read in two statements for a whole page, the lists and the versions
 * the documents stand at, however many records it holds. It asks the versions and the readers directly, never the
 * document book, so that answering a class or a program does not make the file store and the plugins it stands on.
 */
final readonly class AttachedDocumentResources
{
    /**
     * @param  AttachedDocuments  $attached  The lists.
     * @param  DocumentVersions  $versions  The version each document stands at, and who each is for.
     * @param  ReadableDocuments  $readable  Which documents the caller may read.
     * @param  PeopleSets  $sets  Whether a person is in the set a document is for, for a notice.
     * @param  ClockInterface  $clock  The time a person's place in a set is read at.
     */
    public function __construct(
        private AttachedDocuments $attached,
        private DocumentVersions $versions,
        private ReadableDocuments $readable,
        private PeopleSets $sets,
        private ClockInterface $clock,
    ) {}

    /**
     * Each program's documents, those the caller may read, and every one of a program whose list is theirs to see whole.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @param  Caller  $caller  Who is calling, who is given those they may read.
     * @param  list<int>  $wholeTo  The row keys of the programs whose whole list the caller is given, since they set it.
     * @return array<int, list<DocumentSummary>> By the program's row key; a program that carries none is left out.
     */
    public function ofPrograms(array $programKeys, Caller $caller, array $wholeTo = []): array
    {
        return $this->summaries($this->attached->ofPrograms($programKeys), $caller, $wholeTo);
    }

    /**
     * Each certification's documents, those the caller may read, and every one of a certification whose list is
     * theirs to see whole.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @param  Caller  $caller  Who is calling, who is given those they may read.
     * @param  list<int>  $wholeTo  The row keys of the certifications whose whole list the caller is given, since they set it.
     * @return array<int, list<DocumentSummary>> By the certification's row key; a certification that carries none is left out.
     */
    public function ofCertifications(array $certificationKeys, Caller $caller, array $wholeTo = []): array
    {
        return $this->summaries($this->attached->ofCertifications($certificationKeys), $caller, $wholeTo);
    }

    /**
     * A certification's documents that a person reads, as a notice to them names them: one for everyone, and one
     * for a set they are in now, read as a document's set is, while what it follows can still be renewed, and with
     * the document where the set follows it.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  Person  $person  The person.
     * @return list<DocumentSummary> In the certification's order.
     */
    public function ofCertificationFor(int $certificationKey, Person $person): array
    {
        return $this->readBy($this->attached->ofCertifications([$certificationKey])[$certificationKey] ?? [], $person, true);
    }

    /**
     * A program's documents that a person reads, as the confirmation of a registration for one of its classes
     * names them: one for everyone, and one for a set they are in now.
     *
     * @param  int  $programKey  The program's row key.
     * @param  Person  $person  The person.
     * @return list<DocumentSummary> In the program's order.
     */
    public function ofProgramFor(int $programKey, Person $person): array
    {
        return $this->readBy($this->attached->ofPrograms([$programKey])[$programKey] ?? [], $person, false);
    }

    /**
     * Of some documents, those a person reads now, as a notice to them names them: one for everyone, and one
     * for a set they are in now, asked once for each set over the whole list. A set read with its document asks
     * that document; any other is read while what it follows can still be renewed where asked, and plainly
     * where not.
     *
     * @param  list<Document>  $documents  The documents, in order.
     * @param  Person  $person  The person.
     * @param  bool  $whileRenewable  Whether a set of holders counts a person while their holding can still be renewed, as a certification's documents read it.
     * @return list<DocumentSummary> In the order given.
     */
    private function readBy(array $documents, Person $person, bool $whileRenewable): array
    {
        if ($documents === []) {
            return [];
        }
        $current = $this->versions->currentOf($documents);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $forSets = [];
        foreach ($documents as $document) {
            $audience = $document->retired_at === null ? $this->versions->audienceOf($document, $current[$document->id]) : null;
            if ($audience !== null) {
                $forSets[$document->id] = [$document, $audience];
            }
        }
        $keys = $this->sets->documentAskKeys($person, array_values($forSets), $now);
        $reads = [];
        $summaries = [];
        foreach ($documents as $document) {
            if ($document->retired_at !== null) {
                continue;
            }
            if (isset($forSets[$document->id])) {
                [, $audience] = $forSets[$document->id];
                if (! ($reads[$keys[$document->id]] ??= ($whileRenewable || $audience->key->readsWithDocument() ? $this->sets->containsForDocument($audience, $person, $document, $now) : $this->sets->contains($audience, $person, $now)))) {
                    continue;
                }
            }
            $summaries[] = DocumentSummary::of($document, $current[$document->id], true);
        }

        return $summaries;
    }

    /**
     * The summaries of each record's documents, kept to those the caller may read, asked once for each audience
     * among the documents of the records not given whole.
     *
     * @param  array<int, list<Document>>  $lists  Each record's documents, by its row key.
     * @param  Caller  $caller  Who is calling.
     * @param  list<int>  $wholeTo  The row keys of the records whose whole list the caller is given.
     * @return array<int, list<DocumentSummary>>
     */
    private function summaries(array $lists, Caller $caller, array $wholeTo): array
    {
        $every = [];
        $asked = [];
        foreach ($lists as $key => $documents) {
            foreach ($documents as $document) {
                $every[$document->id] = $document;
                if (! in_array($key, $wholeTo, true)) {
                    $asked[$document->id] = $document;
                }
            }
        }
        if ($every === []) {
            return [];
        }
        $current = $this->versions->currentOf(array_values($every));
        // A link given whole to whoever sets the list is asked too, so its address goes only to a caller who may read it.
        foreach ($every as $id => $document) {
            if ($current[$id]->link_url !== null) {
                $asked[$id] = $document;
            }
        }
        $readable = [];
        foreach ($this->readable->among($caller, array_values($asked), $current) as $document) {
            $readable[$document->id] = true;
        }
        $summaries = [];
        foreach ($lists as $key => $documents) {
            foreach ($documents as $document) {
                if (in_array($key, $wholeTo, true) || isset($readable[$document->id])) {
                    $summaries[$key][] = DocumentSummary::of($document, $current[$document->id], isset($readable[$document->id]));
                }
            }
        }

        return $summaries;
    }
}
