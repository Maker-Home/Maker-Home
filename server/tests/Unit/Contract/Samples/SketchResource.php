<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * A sketch as an answer: a field of every type an answer can carry.
 */
#[Example(['id' => 'Sk3tch01', 'title' => 'A sketch', 'note' => null, 'type' => 'draft', 'createdAt' => '2030-01-15T18:00:00Z', 'dueOn' => '2030-02-01', 'labels' => ['wood shop'], 'views' => 12, 'ratio' => 1.5, 'shared' => true, 'parentId' => null, 'counts' => ['wood shop' => 3], 'extras' => ['finish' => 'matte'], 'setting' => 'thin'])]
final readonly class SketchResource
{
    /**
     * @param  PublicId  $id  The sketch's id.
     * @param  string  $title  Its title.
     * @param  ?string  $note  What its drawer noted.
     * @param  SketchType  $type  How far it is.
     * @param  CarbonImmutable  $createdAt  When it was started.
     * @param  string  $dueOn  The day it is due.
     * @param  list<SketchTag>  $tags  Its tags.
     * @param  list<string>  $labels  Its labels.
     * @param  ?SketchOwner  $owner  Who drew it.
     * @param  int  $views  How often it was looked at.
     * @param  float  $ratio  Its width over its height.
     * @param  bool  $shared  Whether others see it.
     * @param  ?PublicId  $parentId  The sketch it was copied from.
     * @param  array<string, int>  $counts  How often each room looked at it.
     * @param  array<string, mixed>  $extras  What its drawer added, as they wrote it.
     * @param  string|float|bool|null  $setting  The value its drawer chose.
     * @param  ?string  $source  What it was drawn from; left out when it was drawn from nothing.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public ?string $note,
        public SketchType $type,
        public CarbonImmutable $createdAt,
        #[Format(StringFormat::Date)] public string $dueOn,
        public array $tags,
        public array $labels,
        public ?SketchOwner $owner,
        public int $views,
        public float $ratio,
        public bool $shared,
        public ?PublicId $parentId,
        public array $counts,
        public array $extras,
        public string|float|bool|null $setting,
        #[MayBeLeftOut] public ?string $source,
    ) {}
}
