<?php

declare(strict_types=1);

namespace App\Http\Resources\Badges;

use App\Models\Badges\BadgeEnrollment as BadgeEnrollmentRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A phone enrolled for a person's badge, as the API gives it (ACC-5, POR-5): its name, when
 * it was enrolled, when its badge was last accepted and, once revoked, when that was. Never its key.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Pixel phone', 'createdAt' => '2030-01-15T14:05:00Z', 'lastUsedAt' => null, 'revokedAt' => null])]
final readonly class BadgeEnrollment
{
    /**
     * @param  PublicId  $id  The enrollment's id, which the phone's codes name.
     * @param  string  $name  What the phone is listed by.
     * @param  \DateTimeInterface  $createdAt  When it was enrolled.
     * @param  ?\DateTimeInterface  $lastUsedAt  When a code of it was last accepted at a reader; null where none was.
     * @param  ?\DateTimeInterface  $revokedAt  When it stopped working for good; null while it works.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public \DateTimeInterface $createdAt,
        #[Derived] public ?\DateTimeInterface $lastUsedAt,
        public ?\DateTimeInterface $revokedAt,
    ) {}

    /**
     * The answer for an enrollment as stored.
     *
     * @param  BadgeEnrollmentRecord  $enrollment  The enrollment.
     * @param  ?\DateTimeInterface  $lastUsedAt  When it was last used, as its uses say; null where never.
     */
    public static function of(BadgeEnrollmentRecord $enrollment, ?\DateTimeInterface $lastUsedAt): self
    {
        return new self($enrollment->publicId(), $enrollment->name, $enrollment->created_at, $lastUsedAt, $enrollment->revoked_at);
    }
}
