<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * A sketch as an answer: a field of every type an answer can carry.
 */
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
     * @param  ?string  $source  Where it was drawn from; left out when it was drawn from nothing.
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
