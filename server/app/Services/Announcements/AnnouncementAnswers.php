<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\PermissionAnswer;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Announcements\Announcement as AnnouncementAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Announcements\Announcement;
use App\Models\Blasts\Blast;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;

/**
 * The answer for an announcement (docs/design.md MSG-12), and who may read which. A visitor reads a current
 * announcement the website shows; anyone signed in, a person or an integration key, reads every current
 * one; a caller who reads every blast reads every one, retired among them, and is given who posted it, its
 * blast and when it was retired. A page is answered in a fixed number of statements however many it holds,
 * and for a caller who is given none of those three, in none.
 */
final readonly class AnnouncementAnswers
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller reads every blast.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  IntegrationKeyService  $keys  The id of the integration key that posted one.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private NamesShown $names,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * Whether a caller reads every announcement, retired among them, and what a blast reader is given of each.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsAll(Caller $caller): bool
    {
        return ! $caller->isNobody() && $this->permissions->holdsForEveryRecord($caller, Permission::MessagesBlastView) === true;
    }

    /**
     * Whether a caller reads an announcement.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  bool  $signedIn  Whether the caller is somebody signed in, a person or a key, and not a visitor.
     * @param  bool  $readsAll  Whether the caller reads every announcement ({@see readsAll()}).
     */
    public static function reads(Announcement $announcement, bool $signedIn, bool $readsAll): bool
    {
        return $readsAll || ($announcement->retired_at === null && ($signedIn || $announcement->on_website));
    }

    /**
     * The answer for one announcement.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Announcement $announcement, Caller $caller): AnnouncementAnswer
    {
        return $this->of([$announcement], $caller, $this->readsAll($caller))[0];
    }

    /**
     * The answers for some announcements, in their order.
     *
     * @param  list<Announcement>  $announcements  The announcements.
     * @param  Caller  $caller  Who is asking.
     * @param  bool  $readsAll  Whether the caller reads every blast, and so is given who posted each.
     * @return list<AnnouncementAnswer>
     */
    public function of(array $announcements, Caller $caller, bool $readsAll): array
    {
        $posters = [];
        $postingKeys = [];
        $blasts = [];
        $shown = static fn (Person $person): bool => false;
        if ($readsAll) {
            $keys = array_values(array_unique(array_filter(array_map(static fn (Announcement $one): ?int => $one->posted_by_person_id, $announcements))));
            $posters = $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
            $postingKeys = $this->keys->publicIdsOf(array_map(static fn (Announcement $one): ?int => $one->posted_by_integration_key_id, $announcements));
            $blastKeys = array_values(array_filter(array_map(static fn (Announcement $one): ?int => $one->blast_id, $announcements)));
            $blasts = $blastKeys === [] ? [] : Blast::query()->whereIn('id', $blastKeys)->get(['id', 'public_id'])->keyBy('id')->all();
            $shown = $this->names->for($caller);
        }
        $answers = [];
        foreach ($announcements as $announcement) {
            $poster = $announcement->posted_by_person_id === null ? null : ($posters[$announcement->posted_by_person_id] ?? null);
            $blast = $announcement->blast_id === null ? null : ($blasts[$announcement->blast_id] ?? null);
            $answers[] = new AnnouncementAnswer(
                $announcement->publicId(),
                $announcement->title,
                $announcement->body,
                $announcement->retired_at === null ? AnnouncementStatus::Current : AnnouncementStatus::Retired,
                $announcement->on_website,
                $announcement->created_at,
                $poster instanceof Person && $shown($poster) ? PersonSummary::of($poster) : null,
                $postingKeys[$announcement->posted_by_integration_key_id ?? 0] ?? null,
                $blast instanceof Blast ? $blast->publicId() : null,
                $announcement->retired_at,
            );
        }

        return $answers;
    }
}
