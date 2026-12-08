<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Requests\RetiredFilter;
use App\Models\Announcements\Announcement;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\PricingLevel;
use App\Models\Hardware\Hardware;
use App\Models\Items\ItemUnit;
use App\Models\MailingLists\MailingList;
use App\Models\People\AffiliationType;
use App\Models\People\ProfileField;
use App\Models\Permissions\Role;
use App\Models\Tools\Tool;
use App\Models\Violations\ViolationType;
use App\Services\Contract\ContractFiles;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * Every list of a record that retires keeps its retired records apart by the one filter (docs/design.md ADM-1,
 * API-5; codingStandards.md, a filter is one query field): `retired`, a yes or no that is false where it is left
 * out. Every model with `retired_at` is named here, with the lists and the neighbors reads of it, each of which
 * the committed contract shows taking the filter, or with the reason it has none; a model added later with
 * `retired_at` fails until it is named. Every list in the contract whose row carries `retiredAt`, and the
 * neighbors read beside it, takes the filter too, and every operation that takes it is one named here. The
 * committed file is read, which other tests hold to what the code generates.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class RetiredFilterRuleTest extends TestCase
{
    /** Each model that retires: the lists and the neighbors reads of it, or the reason it has none. */
    private const array LISTS = [
        Area::class => ['listAreas', 'readAreaNeighbors'],
        Tool::class => ['listTools', 'readToolNeighbors'],
        Hardware::class => ['listHardware', 'readHardwareNeighbors'],
        Course::class => ['listCourses', 'readCourseNeighbors'],
        Certification::class => ['listCertifications', 'readCertificationNeighbors'],
        AffiliationType::class => ['listAffiliationTypes'],
        ViolationType::class => ['listViolationTypes'],
        Announcement::class => ['listAnnouncements', 'readAnnouncementNeighbors'],
        Document::class => ['listDocuments', 'readDocumentNeighbors'],
        MailingList::class => ['listMailingLists', 'readMailingListNeighbors'],
        ItemUnit::class => ['listItemUnits', 'readItemUnitNeighbors'],
        EventCategory::class => 'Its one list is the calendar\'s, open to anyone, which gives no retired category, and its row carries no retiredAt: a retired category is listed nowhere.',
        PricingLevel::class => 'It has no list of its own: an event\'s and a course\'s pricing levels are a part of that record.',
        Role::class => 'A retired role is found by nothing: reading it answers notFound, so no list gives it.',
        ProfileField::class => 'A retired field is found by nothing but its key\'s being taken: reading it answers notFound, so no list gives it.',
    ];

    public function test_every_list_of_a_model_that_retires_takes_the_one_filter_of_the_retired(): void
    {
        $retiring = array_values(array_filter(AuditedModelCensus::applicationModels(), static fn (string $model): bool => array_key_exists('retired_at', (new $model)->getCasts())));
        sort($retiring);
        $named = array_keys(self::LISTS);
        sort($named);
        $this->assertSame($named, $retiring, 'Every model with retired_at is named, with its lists or the reason it has none.');

        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $takes = [];
        $carriesRetiredAt = [];
        foreach ($contract['paths'] as $path => $operations) {
            $operation = is_array($operations) ? ($operations['get'] ?? null) : null;
            if (! is_array($operation)) {
                continue;
            }
            $id = (string) $operation['operationId'];
            foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                if (is_array($parameter) && ($parameter['name'] ?? null) === RetiredFilter::FIELD) {
                    $takes[$id] = $parameter;
                }
            }
            if (self::rowCarriesRetiredAt($contract, $operation)) {
                $carriesRetiredAt[(string) $path] = $id;
            }
        }
        foreach ($contract['paths'] as $path => $operations) {
            $operation = is_array($operations) ? ($operations['get'] ?? null) : null;
            if (is_array($operation) && str_ends_with((string) $path, '/neighbors') && isset($carriesRetiredAt[(string) preg_replace('#/\{[^}]+\}/neighbors$#', '', (string) $path)])) {
                $carriesRetiredAt[(string) $path] = (string) $operation['operationId'];
            }
        }

        $listed = array_merge(...array_values(array_filter(self::LISTS, is_array(...))));
        foreach ([...$listed, ...array_values($carriesRetiredAt)] as $id) {
            $this->assertArrayHasKey($id, $takes, "{$id} lists a record that retires and takes no filter retired.");
            $this->assertFalse($takes[$id]['required'] ?? false, $id);
            $this->assertSame(['type' => 'boolean', 'default' => false], $takes[$id]['schema'] ?? null, "{$id} takes retired as a yes or no, false where it is left out.");
            $this->assertSame(RetiredFilter::WORDS, $takes[$id]['description'] ?? null, "{$id} says what retired asks in the one set of words.");
        }
        $taking = array_keys($takes);
        sort($taking);
        sort($listed);
        $this->assertSame($listed, $taking, 'Every operation that takes retired is a list or a neighbors read named here.');
    }

    /**
     * Whether a list's row, as the contract writes it, carries `retiredAt`.
     *
     * @param  array<string, mixed>  $contract  The contract.
     * @param  array<string, mixed>  $operation  The operation.
     */
    private static function rowCarriesRetiredAt(array $contract, array $operation): bool
    {
        $schemas = (array) ($contract['components']['schemas'] ?? []);
        $answer = $operation['responses']['200']['content']['application/json']['schema'] ?? null;
        $answerName = is_array($answer) ? self::named($answer) : null;
        $items = $answerName === null ? null : ($schemas[$answerName]['properties']['items']['items'] ?? null);
        $rowName = is_array($items) ? self::named($items) : null;

        return $rowName !== null && array_key_exists('retiredAt', (array) ($schemas[$rowName]['properties'] ?? []));
    }

    /**
     * The name of the schema a reference names; null for one written in place.
     *
     * @param  array<mixed>  $schema  The schema.
     */
    private static function named(array $schema): ?string
    {
        $reference = $schema['$ref'] ?? null;

        return is_string($reference) ? substr($reference, strrpos($reference, '/') + 1) : null;
    }
}
