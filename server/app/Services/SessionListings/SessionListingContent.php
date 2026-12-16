<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingPicture;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\CalendarFeeds\CalendarFeedFiles;
use App\Services\Programs\ProgramPictures;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionResources;
use App\Services\Sessions\SessionRules;
use App\Services\SignInPages\FrontendHome;
use App\Support\Api\Caller;
use App\Support\Files\PictureUrls;
use App\Support\FrontendLinks;
use App\Support\SessionListings\ListingRun;
use App\Support\SessionListings\PreparedListing;
use App\Support\SessionListings\SessionListingDestination;

/**
 * What a listing of a session says (docs/design.md EVT-13, EVT-38, EVT-2, EVT-28, EVT-29, R421), built
 * from what a caller who is nobody is answered of the session, and from nothing else, so nothing of a person
 * goes to any place: the title, the text, the link to the session's page here, its start and end, its place in
 * words and how a person comes. A session for members is posted in the short form a visitor is given: its
 * title, its start and end and the words that say who it is for, with no place and no picture. A run of repeats
 * names the dates of its sessions that still stand and are still to come, and is told from the first of those.
 * The listing carries the session's picture, where a visitor is given one, by the frontend's URL of it,
 * which anyone can read. The digest is of exactly what is said, the picture by its id, so a new picture is a
 * change.
 */
final readonly class SessionListingContent
{
    /** What a place online is called in a listing. */
    private const string ONLINE = 'Online';

    /**
     * @param  SessionResources  $resources  Each session as the calendar answers it.
     * @param  ProgramAudiences  $audiences  A visitor, as the calendar sees one.
     * @param  SessionDays  $days  The time now.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  ProgramPictures  $pictures  The picture of the session's program, with its file's type.
     * @param  SessionRules  $rules  How a person comes, its program's, where the answer leaves it out.
     */
    public function __construct(
        private SessionResources $resources,
        private ProgramAudiences $audiences,
        private SessionDays $days,
        private FrontendHome $frontendHome,
        private ProgramPictures $pictures,
        private SessionRules $rules,
    ) {}

    /**
     * What the run's listing says now; null while no first-party frontend is registered, since a listing links
     * to the session's page.
     *
     * @param  ListingRun  $run  The run.
     */
    public function of(ListingRun $run): ?PreparedListing
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $visitor = $this->audiences->viewerOf(Caller::nobody());
        $told = $run->standing === [] ? [$run->head] : $run->standing;
        $resources = $this->resources->calendar($told, $visitor, null, byId: true);
        $now = $this->days->now();
        $source = null;
        foreach ($resources as $index => $answer) {
            if ($answer->endsAt > $now) {
                $source ??= [$told[$index], $answer];
            }
        }
        [$session, $answer] = $source ?? [$told[0], $resources[0]];
        $dates = [];
        foreach ($run->repeats ? $resources : [$answer] as $each) {
            if (! $run->repeats || $each->endsAt > $now) {
                $dates[] = self::dateOf($each);
            }
        }
        if ($dates === []) {
            $dates = [self::dateOf($answer)];
        }
        usort($dates, static fn (SessionListingDate $one, SessionListingDate $other): int => $one->startsAt <=> $other->startsAt);
        $title = $answer->title;
        $text = $answer->whole ? (string) $answer->descriptionText : (string) $answer->forWhom;
        $link = $frontend->to(CalendarFeedFiles::EVENT_PAGE_PATH.$answer->id->value);
        $place = $answer->whole ? self::placeOf($answer) : '';
        $registration = $answer->registration ?? $this->rules->one($session)->program->registration;
        $shown = $answer->picture === null ? null : ($this->pictures->of([$session->program_id])[$session->program_id] ?? null);
        $picture = $shown === null ? null : new SessionListingPicture($frontend->to(PictureUrls::programPicturePath($answer->program->id, $shown[0]->publicId())), $shown[1]->file_type->mediaType(), $shown[0]->width, $shown[0]->height);
        $digest = hash('sha256', (string) json_encode([
            $title,
            $text,
            $link,
            array_map(static fn (SessionListingDate $date): array => [$date->startsAt->format(\DATE_ATOM), $date->endsAt->format(\DATE_ATOM)], $dates),
            $place,
            $registration->value,
            // Left out for none, so the digest of a listing with no picture is what it was before pictures.
            ...($shown === null ? [] : [$shown[0]->public_id]),
        ], \JSON_THROW_ON_ERROR));

        return new PreparedListing($title, $text, $link, $dates, $place, $registration, $digest, $picture);
    }

    /**
     * The digest of what a place shows of a listing: of the whole listing for a publisher, which is handed
     * all of it, and of its post's own values for a message transport, which shows those alone, so a
     * change a transport's post would not show posts nothing there.
     *
     * @param  SessionListingDestination  $place  The place.
     * @param  PreparedListing  $prepared  What the listing says now.
     */
    public function digestAt(SessionListingDestination $place, PreparedListing $prepared): string
    {
        return $place->isTransport() ? hash('sha256', (string) json_encode($this->noticeValues($prepared), \JSON_THROW_ON_ERROR)) : $prepared->digest;
    }

    /**
     * The values a transport's post of a listing carries: the title, when it is, where it is and the link.
     *
     * @param  PreparedListing  $prepared  What the listing says now.
     * @return array<string, string>
     */
    public function noticeValues(PreparedListing $prepared): array
    {
        return [
            SessionListingNotices::TITLE => $prepared->title,
            SessionListingNotices::WHEN => $this->when($prepared),
            SessionListingNotices::PLACE => $prepared->location,
            SessionListingNotices::LINK => $prepared->link,
        ];
    }

    /**
     * When the session is, in words, in the organization's time: its first date, with how many more there
     * are.
     *
     * @param  PreparedListing  $prepared  What the listing says.
     */
    private function when(PreparedListing $prepared): string
    {
        $first = $prepared->dates[0] ?? null;
        if ($first === null) {
            return 'a time still to be set';
        }
        $words = $this->days->local($first->startsAt)->format('l j F \a\t g:i a');
        $more = count($prepared->dates) - 1;

        return match (true) {
            $more === 0 => $words,
            $more === 1 => $words.', and 1 more date',
            default => $words.", and {$more} more dates",
        };
    }

    /**
     * A session's start and end, as a listing names them.
     *
     * @param  SessionResource  $answer  The session, as the calendar answers it.
     */
    private static function dateOf(SessionResource $answer): SessionListingDate
    {
        return new SessionListingDate(\DateTimeImmutable::createFromInterface($answer->startsAt)->setTimezone(new \DateTimeZone('UTC')), \DateTimeImmutable::createFromInterface($answer->endsAt)->setTimezone(new \DateTimeZone('UTC')));
    }

    /**
     * Where a session answered whole is, in words: its area's name, the words of a place elsewhere, or that
     * it is online, whose link a listing never holds; empty for none.
     *
     * @param  SessionResource  $answer  The session, answered whole.
     */
    private static function placeOf(SessionResource $answer): string
    {
        $place = $answer->place;
        if ($place === null) {
            return '';
        }

        return match ($place->type) {
            SessionPlaceType::Area => (string) $place->area?->name,
            SessionPlaceType::Elsewhere => (string) $place->words,
            SessionPlaceType::Online => self::ONLINE,
        };
    }
}
