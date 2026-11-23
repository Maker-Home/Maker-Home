<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Areas\AreaRequirements;
use App\Services\Certifications\Certifications;
use App\Services\Requirements\Requirements;
use App\Support\Access\PlaceRequirement;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * What tools and areas require (docs/design.md CERT-2, ACC-2): the one place a tool's list of
 * certifications and an area's are set, and where each is read for a place's answer. Who may set them is
 * the permission function's; each change is audited.
 *
 * A list is sent whole and replaces the one before, ten at most, each certification once. A tool asks for
 * every one it lists; an area's says of each whether the area marks it as required. Setting takes the tool
 * or the area for update, so two settings take turns, and takes each certification named for update, in
 * the order of its row key, so it is not deleted while it is attached: deleting one still attached is
 * refused. A certification not found, or deleted, is refused, and a retired tool or area takes no list.
 * Who may come in is never stored: the decider works it out from these rows at each check (P6).
 */
final readonly class PlaceRequirements
{
    /** The most certifications one tool or one area names. */
    public const int MOST = 10;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  Certifications  $certifications  Each certification named, taken for update.
     * @param  Requirements  $lists  Checks the agreements an area's list names.
     * @param  AreaRequirements  $areaRequirements  Writes an area's list.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Certifications $certifications,
        private Requirements $lists,
        private AreaRequirements $areaRequirements,
    ) {}

    /**
     * Set what a tool requires. The caller has its actor set.
     *
     * @param  Tool  $tool  The tool the path named.
     * @param  list<string>  $certificationIds  The certifications' public ids as sent, each once, ten at most.
     * @return Tool|Refusal The tool, or a refusal with code `unknownReference` for a certification not
     *                      found or deleted, or `notFound` for a tool that is retired.
     */
    public function setForTool(Tool $tool, array $certificationIds): Tool|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($tool, $certificationIds): Tool|Refusal {
            $locked = Tool::query()->whereKey($tool->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $found = $this->locked($certificationIds, static fn (int $index): string => "certificationIds.{$index}");
            if ($found instanceof Refusal) {
                return $found;
            }
            $kept = [];
            foreach (ToolCertification::query()->where('tool_id', $locked->id)->orderBy('id')->get()->all() as $row) {
                if (! isset($found[$row->certification_id])) {
                    $row->delete();

                    continue;
                }
                $kept[$row->certification_id] = true;
            }
            foreach (array_keys($found) as $key) {
                if (! isset($kept[$key])) {
                    (new ToolCertification(['tool_id' => $locked->id, 'certification_id' => $key]))->save();
                }
            }

            return $locked;
        });
    }

    /**
     * Set what an area requires: the certifications attached to it, and, where it is sent, its list of
     * requirements (ACC-30), whole, in one transaction under the area's lock, so a refusal of either writes
     * nothing. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  list<array{certificationId: string, required: bool}>  $certifications  Each certification as
     *                                                                                sent, each once, ten at most.
     * @param  ?list<array{type: RequirementType, documentId: ?string, accepts: ?CredentialAccepts}>  $requirements  The list as sent; null to leave it unchanged.
     * @return Area|Refusal The area, or a refusal with code `unknownReference` for a certification not
     *                      found or deleted, or for an agreement not in use, or `notFound` for an area
     *                      that is retired.
     */
    public function setForArea(Area $area, array $certifications, ?array $requirements = null): Area|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($area, $certifications, $requirements): Area|Refusal {
            $locked = Area::query()->whereKey($area->id)->lockForUpdate()->first();
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $found = $this->locked(array_column($certifications, 'certificationId'), static fn (int $index): string => "certifications.{$index}.certificationId");
            if ($found instanceof Refusal) {
                return $found;
            }
            $listed = $requirements === null ? null : $this->lists->checked($requirements);
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $required = [];
            foreach ($certifications as $index => $line) {
                $required[array_keys($found)[$index]] = $line['required'];
            }
            foreach (AreaCertification::query()->where('area_id', $locked->id)->orderBy('id')->get()->all() as $row) {
                if (! array_key_exists($row->certification_id, $required)) {
                    $row->delete();

                    continue;
                }
                $row->required = $required[$row->certification_id];
                if ($row->isDirty()) {
                    $row->save();
                }
                unset($required[$row->certification_id]);
            }
            foreach ($required as $key => $isRequired) {
                (new AreaCertification(['area_id' => $locked->id, 'certification_id' => $key, 'required' => $isRequired]))->save();
            }
            if ($listed !== null) {
                $this->areaRequirements->set($locked, $listed);
            }

            return $locked;
        });
    }

    /**
     * What a tool requires, as its read shows it: what it lists, then each one an area above marks as
     * required, the nearest area first; each once, by name within each.
     *
     * @param  Tool  $tool  The tool, saved.
     * @param  AreaChain  $chain  Its area and every area above it; empty for a tool in no area.
     * @return list<PlaceRequirement>
     */
    public function ofTool(Tool $tool, AreaChain $chain): array
    {
        $own = ToolCertification::query()->where('tool_id', $tool->id)->pluck('certification_id')->map(static fn (mixed $key): int => (int) $key)->all();

        return $this->shown(array_fill_keys($own, true), $chain->areas);
    }

    /**
     * What an area requires, as its read shows it: what is attached to it, each saying whether it is
     * marked required, then each one an area above marks as required, the nearest area first.
     *
     * @param  AreaChain  $chain  The area and every area above it, the area first.
     * @return list<PlaceRequirement>
     */
    public function ofArea(AreaChain $chain): array
    {
        $area = $chain->areas[0] ?? throw new \LogicException('An area is the first of its chain.');
        $own = [];
        foreach (AreaCertification::query()->where('area_id', $area->id)->get() as $row) {
            $own[$row->certification_id] = $row->required;
        }

        return $this->shown($own, array_slice($chain->areas, 1));
    }

    /**
     * The place's own and those marked required above it, read in two statements.
     *
     * @param  array<int, bool>  $own  The place's own, whether each is required, by row key.
     * @param  list<Area>  $above  The areas above it, the nearest first.
     * @return list<PlaceRequirement>
     */
    private function shown(array $own, array $above): array
    {
        $from = [];
        if ($above !== []) {
            $order = array_flip(array_map(static fn (Area $area): int => $area->id, $above));
            $byKey = [];
            foreach ($above as $area) {
                $byKey[$area->id] = $area;
            }
            $rows = AreaCertification::query()->whereIn('area_id', array_keys($byKey))->where('required', true)->get()->all();
            usort($rows, static fn (AreaCertification $one, AreaCertification $other): int => $order[$one->area_id] <=> $order[$other->area_id]);
            foreach ($rows as $row) {
                if (! array_key_exists($row->certification_id, $own) && ! isset($from[$row->certification_id])) {
                    $from[$row->certification_id] = $byKey[$row->area_id];
                }
            }
        }
        $keys = [...array_keys($own), ...array_keys($from)];
        if ($keys === []) {
            return [];
        }
        $certifications = Certification::query()->whereIn('id', $keys)->orderBy('name')->orderBy('id')->get()->all();
        $shown = [];
        foreach ($certifications as $certification) {
            if (array_key_exists($certification->id, $own)) {
                $shown[] = new PlaceRequirement($certification, $own[$certification->id], null);
            }
        }
        foreach ($above as $area) {
            foreach ($certifications as $certification) {
                if (($from[$certification->id] ?? null)?->id === $area->id) {
                    $shown[] = new PlaceRequirement($certification, true, $area);
                }
            }
        }

        return $shown;
    }

    /**
     * Each certification named, not deleted, taken for update in the order of its row key.
     *
     * @param  list<string>  $ids  The public ids as sent, in order.
     * @param  \Closure(int): string  $field  The field that named the one at an index.
     * @return array<int, Certification>|Refusal By row key, in the order sent; a refusal with code
     *                                           `unknownReference` for one not found or deleted.
     */
    private function locked(array $ids, \Closure $field): array|Refusal
    {
        $records = [];
        foreach ($ids as $index => $id) {
            $record = $this->certifications->record($id);
            if ($record === null || $record->retired_at !== null) {
                return self::unknown($field($index));
            }
            $records[$index] = $record;
        }
        $order = $records;
        uasort($order, static fn (Certification $one, Certification $other): int => $one->id <=> $other->id);
        foreach ($order as $index => $record) {
            if ($this->certifications->inUseForUpdate($record->public_id) === null) {
                return self::unknown($field($index));
            }
        }
        $found = [];
        foreach ($records as $record) {
            $found[$record->id] = $record;
        }

        return $found;
    }

    /**
     * The refusal of a certification not found or deleted.
     *
     * @param  string  $field  The field that named it.
     */
    private static function unknown(string $field): Refusal
    {
        $words = 'There is no such certification.';

        return new Refusal(RefusalCode::UnknownReference, $words.' Choose one from the list.', "{$field} names no record the caller may use here.", [$field => $words]);
    }
}
