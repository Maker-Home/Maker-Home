<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Support\Stubs\SinglePurposeLinkTypes;

/**
 * The record behind each type of subject a single-purpose link is issued for (docs/design.md SEC-32,
 * API-19, API-24): the part that owns the type of record registers, once, from its own service provider's
 * `boot()`, how a public id is found and to whom a link for it goes. A link's token reaches the record
 * found here and what is under it. Whether the record still stands is a question apart, answered in
 * {@see SinglePurposeLinkTypes}. A type of subject no part has registered finds nothing, so no link is
 * issued for it and none is exchanged.
 */
final class LinkSubjects
{
    /** @var array<string, \Closure(string): ?LinkSubject> By the subject's value. */
    private array $finders = [];

    /**
     * Register how records of one type of subject are found.
     *
     * @param  SinglePurposeLinkSubject  $subject  The type of record.
     * @param  \Closure(string): ?LinkSubject  $find  Given a public id, the record with whom a link for it
     *                                                goes to; null where no such record is. It reads and
     *                                                never writes.
     *
     * @throws \LogicException When the type has a finder already.
     */
    public function add(SinglePurposeLinkSubject $subject, \Closure $find): void
    {
        if (isset($this->finders[$subject->value])) {
            throw new \LogicException("The subject of links {$subject->value} has a finder already.");
        }
        $this->finders[$subject->value] = $find;
    }

    /**
     * Whether a part finds records of a type of subject.
     *
     * @param  SinglePurposeLinkSubject  $subject  The type of record.
     */
    public function isAdded(SinglePurposeLinkSubject $subject): bool
    {
        return isset($this->finders[$subject->value]);
    }

    /**
     * The record of a type of subject by its public id; null where no part finds that type or no such
     * record is.
     *
     * @param  SinglePurposeLinkSubject  $subject  The type of record.
     * @param  string  $publicId  The record's public id.
     */
    public function find(SinglePurposeLinkSubject $subject, string $publicId): ?LinkSubject
    {
        $find = $this->finders[$subject->value] ?? null;

        return $find === null ? null : $find($publicId);
    }
}
