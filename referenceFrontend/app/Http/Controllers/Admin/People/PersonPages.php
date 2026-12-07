<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\Support\Admin\PersonSections;
use App\Support\Search\TypedWords;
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
     * @param  array<string, string>  $query  What its query carries, such as where it was opened from or the run a refresh started.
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
     * @param  array<string, string>  $query  What its query carries: where the person's page was opened from.
     */
    public function merge(string $personId, string $mergedPersonId, array $query = []): string
    {
        return $this->urls->route('admin.people.merge', ['personId' => $personId, 'mergedPersonId' => $mergedPersonId, ...$query]);
    }

    /**
     * Add guardian, the search a guardian is found with.
     *
     * @param  string  $personId  The person the guardian is for.
     * @param  ?string  $find  The words searched for; null for none.
     * @param  array<string, string>  $query  What its query carries besides: where the person's page was opened from.
     */
    public function findGuardian(string $personId, ?string $find, array $query = []): string
    {
        return $this->urls->route('admin.people.guardians.find', ['personId' => $personId, ...($find === null ? [] : [TypedWords::FIELD => $find]), ...$query]);
    }

    /**
     * The Access section of a person's page.
     *
     * @param  string  $personId  The person's id.
     * @param  array<string, string>  $query  What its query carries: where the page was opened from.
     */
    public function access(string $personId, array $query = []): string
    {
        return $this->person($personId, $query).'#'.PersonSections::ACCESS;
    }

    /**
     * The Messages section of a person's page.
     *
     * @param  string  $personId  The person's id.
     * @param  array<string, string>  $query  What its query carries: where the page was opened from.
     */
    public function messages(string $personId, array $query = []): string
    {
        return $this->person($personId, $query).'#'.PersonSections::MESSAGES;
    }
}
