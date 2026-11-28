<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\Support\Admin\PersonSections;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The addresses the people forms send the browser back to.
 */
final readonly class PersonPages
{
    /**
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * A person's page.
     *
     * @param  string  $personId  The person's id.
     * @param  array<string, string>  $query  What its query carries, such as the run a refresh started.
     */
    public function person(string $personId, array $query = []): string
    {
        return $this->urls->route('admin.people.show', ['personId' => $personId, ...$query]);
    }

    /**
     * The page that merges one record into another.
     *
     * @param  string  $personId  The record kept.
     * @param  string  $mergedPersonId  The record merged into it.
     */
    public function merge(string $personId, string $mergedPersonId): string
    {
        return $this->urls->route('admin.people.merge', ['personId' => $personId, 'mergedPersonId' => $mergedPersonId]);
    }

    /**
     * Add guardian, the search a guardian is found with.
     *
     * @param  string  $personId  The person the guardian is for.
     * @param  ?string  $find  The words searched for; null for none.
     */
    public function findGuardian(string $personId, ?string $find): string
    {
        return $this->urls->route('admin.people.guardians.find', ['personId' => $personId, ...($find === null ? [] : [PersonSearch::FIND => $find])]);
    }

    /**
     * The Access section of a person's page.
     *
     * @param  string  $personId  The person's id.
     */
    public function access(string $personId): string
    {
        return $this->person($personId).'#'.PersonSections::ACCESS;
    }

    /**
     * The Messages section of a person's page.
     *
     * @param  string  $personId  The person's id.
     */
    public function messages(string $personId): string
    {
        return $this->person($personId).'#'.PersonSections::MESSAGES;
    }
}
