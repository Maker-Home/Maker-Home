<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\Teaching;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\StandingPermissions;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\SignIn\ReadCurrentTokenRequest;
use App\Http\Resources\Reference;
use App\Http\Resources\SignIn\CurrentToken;
use App\Http\Resources\SignIn\FactorProof;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;
use App\Support\Files\PictureAddresses;
use App\Support\PublicId;
use App\Support\SignIn\CurrentAccessToken;

/**
 * Read what the server holds about the token in use (docs/design.md API-15, SSO-14, SEC-21, R580): who it
 * stands for, with their name, their sign-in address and the permission keys they hold apart from any
 * one record, its client, its scopes and times, when each factor was last proven in its sign-in session,
 * whether the person's roles count now, whether they teach a class that is coming up or whose attendance is
 * not submitted, whether they may schedule a class of a course they teach, whether they are on a family account, whether they are a member: in good standing or in grace now, by the one answer to where a person stands ({@see MembershipStatuses}), and the address of their picture, by the same answer the person's own read gives ({@see PersonPhotoFiles::getGivenPhotos()}), so the header shows it. It is the one read of who is calling: a page's frame asks it
 * and nothing else about the caller. The token is never in a path, so it is the current one, and the
 * answer names nobody but the person it stands for. Whether the roles count, and which keys are held,
 * are the permission function's own answers ({@see RolePowers}, {@see StandingPermissions}), so the
 * token never says they are live where a call a role allows would be told a second factor is needed,
 * and nothing about what is held is worked out here.
 *
 * Its largest cost is a fixed number of statements, the same for a person with one role and with
 * twenty: the person's sign-in address, their roles' holdings, their standing, whether they teach, whether they may schedule
 * a class, their place in a household and their picture are each read once.
 *
 * A caller names in `include` what to give beside it (API-25, API-27, R577): what the app the token was issued
 * through keeps about the person (`appData`), as readAppData answers it. The answer then carries `included`,
 * `includable` and `includeWaiting`; without `include` the token alone is answered.
 */
final readonly class ReadCurrentToken
{
    /**
     * @param  SignInSessionRepository  $sessions  Until when the roles count in the session.
     * @param  RolePowers  $powers  Whether they count for the caller now.
     * @param  StandingPermissions  $held  The permission keys the caller holds apart from any record.
     * @param  SignInAddressRepository  $signIns  The address the person signs in with.
     * @param  Teaching  $teaching  Whether the person teaches now.
     * @param  CourseInstructorList  $courseInstructors  Whether the person may schedule a class of a course.
     * @param  HouseholdRepository  $households  Whether the person is on a family account.
     * @param  MembershipStatuses  $standings  Whether the person is a member now.
     * @param  PersonPhotoFiles  $photos  Whether the person has a picture, and when it was kept.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  PictureAddresses  $addresses  The address of the person's picture.
     */
    public function __construct(
        private SignInSessionRepository $sessions,
        private RolePowers $powers,
        private StandingPermissions $held,
        private SignInAddressRepository $signIns,
        private Teaching $teaching,
        private CourseInstructorList $courseInstructors,
        private HouseholdRepository $households,
        private MembershipStatuses $standings,
        private PersonPhotoFiles $photos,
        private IncludeReader $includes,
        private PictureAddresses $addresses,
    ) {}

    /**
     * The token in use.
     *
     * @param  ReadCurrentTokenRequest  $request  The call, which carries its token, and the includes named.
     *
     * @throws \LogicException When no token came, which the permission step never lets through.
     */
    public function __invoke(ReadCurrentTokenRequest $request): CurrentToken
    {
        $token = CurrentAccessToken::of($request) ?? throw new \LogicException('members.signIn.mine.view is for a person: the permission step refuses a call without a token.');
        $session = $token->session;
        $personal = $session->isPersonalToken();
        $browser = $session->isBrowser();
        $factors = [];
        foreach (SignInFactor::cases() as $factor) {
            $at = $session->provenAt($factor);
            if ($at !== null) {
                $factors[] = new FactorProof($factor, $at);
            }
        }
        // A personal token's powers are live while its person has a second factor set up, with no time they lapse at.
        $live = $this->powers->isLive(Caller::of($request));
        $powersUntil = $browser && $live ? $this->sessions->getRolePowersUntil($session) : null;
        $clientId = ! $browser || $token->clientId === null ? null : PublicId::fromText($token->clientId);
        $person = $session->signedInPerson();
        $photo = $this->photos->getGivenPhotos([$person->id])[$person->id] ?? null;

        $current = new CurrentToken(
            Reference::of($person),
            $this->signIns->findForPerson($person)?->value,
            $this->held->listGrantedWithoutRecords(Caller::of($request)),
            $clientId instanceof PublicId ? $clientId : null,
            $personal ? $session->publicId() : null,
            $token->scopes,
            $token->issuedAt,
            $token->expiresAt,
            $browser ? $session->publicId() : null,
            $factors,
            $browser ? $powersUntil !== null : $live,
            $powersUntil,
            $this->teaching->isInstructor($person),
            $this->courseInstructors->hasSchedulableCourse($person->id),
            $this->households->findMember($person) !== null,
            $this->standings->getStatusNow($person)->standing?->isMember() ?? false,
            $photo === null ? null : $this->addresses->ofPerson($person->publicId(), $photo->keptAt),
        );

        return $request->sentInclude() ? $current->withIncluded($this->includes->read(Caller::of($request), $person, $person->publicId(), $request->includes())) : $current;
    }
}
