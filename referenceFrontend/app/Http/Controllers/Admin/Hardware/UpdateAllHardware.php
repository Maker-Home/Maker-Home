<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareRelease;
use App\ApiClient\InstallHardwareReleaseRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\HardwareReads;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\RecordTags;
use App\Support\Admin\ReleaseVersions;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /admin/hardware/updates`: Update all orders the release chosen onto each piece it fits
 * (docs/design.md HW-15), one `installHardwareRelease` for each, with the version tag and the version stated
 * that the form was drawn with for that piece ({@see ShowUpdateAllHardware}, one read of the list): each
 * piece the form named that is of the release's type, holds a working key, was seen in the last
 * {@see SEEN_WITHIN_HOURS} hours and is among those the list gives the person now. A piece that states a
 * version higher than the release's is left out, since going back is done one piece at a time on its own
 * Update, and so is one that states the release's version already. An order refused as changed since the
 * form was drawn is counted as refused, in the server's words, and is made again from the form opened
 * again: a tag read here would order over a version the person has not seen.
 *
 * The answer says how many were ordered and why any were left out, and goes back to the Hardware page.
 * Where some orders were refused, or none was made, it says how many of how many, and the server's words
 * for the first refused, with its piece's name, in the form, which stays open. Where the first order asks
 * the person to confirm it is them, the dialog is asked, and the whole press is sent again after it: the
 * reauthentication stands for every order that follows.
 */
final readonly class UpdateAllHardware
{
    /** The form's name on its page. */
    public const string FORM = 'updateAll';

    /** How recently a piece was seen to be ordered. */
    public const int SEEN_WITHIN_HOURS = 24;

    /** The refusals of a first order that the dialog that confirms it is you answers. */
    private const array ASKS_THE_DIALOG = [RefusalCode::ReauthenticationNeeded, RefusalCode::SecondFactorNeeded];

    /**
     * @param  ApiClient  $api  The API.
     * @param  HardwareReads  $reads  The release chosen and the pieces.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  What was done, or the orders refused.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now, for when each piece was last seen.
     * @param  UrlGenerator  $urls  The Hardware page and the form.
     */
    public function __construct(
        private ApiClient $api,
        private HardwareReads $reads,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Order them.
     *
     * @param  Request  $request  The form, with the release chosen.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.hardware.updateAll');
        $releaseId = FormInput::filled($request, UpdateHardware::RELEASE_FIELD);
        $releases = $this->reads->releases();
        if ($releases instanceof Refusal) {
            return $this->outcome->refused($request, $releases, 'listHardwareReleases', self::FORM, $backTo);
        }
        $release = array_values(array_filter($releases, static fn (HardwareRelease $one): bool => $one->id === $releaseId))[0] ?? null;
        if ($release === null) {
            return $this->sayRefused($request, new ShownRefusal(RefusalCode::Malformed->value, 'Choose a version.', [UpdateHardware::RELEASE_FIELD => 'Choose a version.']), $backTo);
        }
        $read = $this->reads->hardware();
        if ($read instanceof Refusal) {
            return $this->outcome->refused($request, $read, 'listHardware', self::FORM, $backTo);
        }
        $higher = 0;
        $already = 0;
        $pieces = [];
        foreach ($read['items'] as $piece) {
            if (! is_string($request->input(RecordTags::FIELD.'.'.$piece->id))) {
                continue;
            }
            match ($this->fits($piece, $release, $this->stated($request, $piece->id))) {
                'yes' => $pieces[] = $piece,
                'higher' => $higher++,
                'already' => $already++,
                default => null,
            };
        }
        $ordered = 0;
        $refused = [];
        foreach ($pieces as $piece) {
            $tag = RecordTags::sent($request, $piece->id);
            if ($tag === null) {
                continue;
            }
            $answer = $this->api->installHardwareRelease($piece->id, new InstallHardwareReleaseRequest($release->id, $this->stated($request, $piece->id)), $tag);
            if (! $answer instanceof Refusal) {
                $ordered++;

                continue;
            }
            if ($ordered === 0 && $refused === [] && in_array(RefusalCode::tryFrom($answer->error->code), self::ASKS_THE_DIALOG, true)) {
                return $this->outcome->refused($request, $answer, 'installHardwareRelease', self::FORM, $backTo, ['hardwareId' => $piece->id]);
            }
            $refused[] = [$piece->name, $this->refusals->forPerson($answer, 'installHardwareRelease')];
        }
        $said = $this->said($release, $ordered, count($pieces), $higher, $already);
        if ($refused !== []) {
            [$name, $first] = $refused[0];

            return $this->sayRefused($request, new ShownRefusal($first->code, $said.' '.count($refused).' refused. '.$name.': '.$first->message, [], $first->permission), $backTo);
        }
        if ($ordered === 0) {
            return $this->sayRefused($request, new ShownRefusal(RefusalCode::Malformed->value, $said), $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.hardware.index'), $said);
    }

    /**
     * Whether Update all orders a release onto a piece, and why not where it does not: `yes`; `higher`
     * where the form showed it stating a higher version; `already` where it showed the release's; `no`
     * where it is of another type, holds no working key or was not seen in time.
     *
     * @param  Hardware  $piece  The piece, as the list reads it now.
     * @param  HardwareRelease  $release  The release.
     * @param  ?string  $stated  The version the form showed it stating; null for none.
     * @return 'yes'|'higher'|'already'|'no'
     */
    private function fits(Hardware $piece, HardwareRelease $release, ?string $stated): string
    {
        if ($piece->type !== $release->type || ! self::seenLately($piece, $this->clock->now())) {
            return 'no';
        }

        return match (true) {
            ReleaseVersions::higher($stated, $release->version) => 'higher',
            ReleaseVersions::same($stated, $release->version) => 'already',
            default => 'yes',
        };
    }

    /**
     * Whether a piece is one Update all may order: its type takes releases, it holds a working key, and it
     * was seen in the last {@see SEEN_WITHIN_HOURS} hours.
     *
     * @param  Hardware  $piece  The piece.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public static function seenLately(Hardware $piece, \DateTimeImmutable $now): bool
    {
        return HardwareWords::mayBeUpdated($piece) && $piece->lastSeenAt !== null && $piece->lastSeenAt >= $now->modify('-'.self::SEEN_WITHIN_HOURS.' hours');
    }

    /**
     * The version the form showed a piece stating.
     *
     * @param  Request  $request  The form.
     * @param  string  $hardwareId  The piece's id.
     * @return ?string Null where it showed none.
     */
    private function stated(Request $request, string $hardwareId): ?string
    {
        $stated = $request->input(UpdateHardware::STATED_FIELD.'.'.$hardwareId);

        return is_string($stated) && $stated !== '' ? $stated : null;
    }

    /**
     * What was done, in words: how many were ordered, of how many where some were refused, and how many
     * were left out and why.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  int  $ordered  How many were ordered.
     * @param  int  $tried  How many were sent an order.
     * @param  int  $higher  How many were left out for a higher version.
     * @param  int  $already  How many were left out for running the release.
     */
    private function said(HardwareRelease $release, int $ordered, int $tried, int $higher, int $already): string
    {
        $words = $tried === 0
            ? 'No '.strtolower(HardwareWords::type($release->type)).' to update: none was seen in the last '.self::SEEN_WITHIN_HOURS.' hours that runs a lower version.'
            : 'Update ordered for '.($ordered === $tried ? '' : $ordered.' of ').HardwareWords::count($release->type, $tried).'.';
        if ($higher > 0) {
            $words .= ' '.$higher.' left out: '.($higher === 1 ? 'it runs' : 'they run').' a higher version. Update '.($higher === 1 ? 'it' : 'each').' on its row to go back.';
        }
        if ($already > 0) {
            $words .= ' '.$already.' already '.($already === 1 ? 'runs' : 'run').' '.$release->version.'.';
        }

        return $words;
    }

    /**
     * Back to the form with what to say, which stays open with it.
     *
     * @param  Request  $request  The form.
     * @param  ShownRefusal  $refusal  What to say.
     * @param  string  $backTo  The form's page.
     */
    private function sayRefused(Request $request, ShownRefusal $refusal, string $backTo): RedirectResponse
    {
        $this->feedback->refused($refusal, self::FORM);
        $request->flashOnly([UpdateHardware::RELEASE_FIELD]);

        return new RedirectResponse($backTo, 303);
    }
}
