<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Registrations\Registration;
use Psr\Log\LoggerInterface;

/**
 * The sentence with the link of a session pass that a registration's confirmation carries (docs/design.md
 * EVT-33, SEC-36, R42): "Your pass for the day:" and the link of the page that shows it, one for each seat
 * priced as a nonmember's. Several seats are labeled by their place, as their links that manage them are,
 * and a member's seat has none, since a member shows their badge (D303).
 *
 * Each pass is issued here, in the worker that sends the message, and its text goes into the sentence and
 * nowhere else: the sentence is a secret value of its notice. Where no first-party frontend is registered, no link
 * can be made, so no pass is issued and the sentence is empty.
 */
final readonly class SessionPassSentences
{
    /** The name of the secret value of a notice that holds the sentence. */
    public const string PARAMETER = 'pass';

    /** The words before a pass's link. */
    public const string WORDS = 'Your pass for the day';

    /** The made-up sentence a preview and a test send are filled with. */
    public const string SAMPLE = self::WORDS.': https://members.example.org'.RegistrationLinks::PASS_PATH.'?event=sample#mhp_sample';

    /**
     * @param  SessionPasses  $passes  Issues each pass.
     * @param  RegistrationLinks  $links  The link of the page that shows it.
     * @param  LoggerInterface  $log  Notes a pass not issued for want of a first-party frontend.
     */
    public function __construct(
        private SessionPasses $passes,
        private RegistrationLinks $links,
        private LoggerInterface $log,
    ) {}

    /**
     * Issue a pass for each seat priced as a nonmember's, and say them.
     *
     * @param  list<Registration>  $seats  The seats the confirmation tells of, in the order it numbers them.
     * @return string The sentences, one for each pass, or empty where no seat is given one.
     */
    public function issued(array $seats): string
    {
        $given = array_filter($seats, SessionPasses::isFor(...));
        if ($given === []) {
            return '';
        }
        if (! $this->links->passPageLinked()) {
            $this->log->warning('No session pass issued: no first-party frontend is registered for its link to open', ['registrationId' => array_values($given)[0]->public_id]);

            return '';
        }
        $said = [];
        foreach ($given as $place => $registration) {
            $link = $this->links->passLink($registration, $this->passes->issue($registration));
            if ($link !== null) {
                $said[] = self::sentence($link, count($seats) === 1 ? null : $place + 1);
            }
        }

        return implode(' ', $said);
    }

    /**
     * One pass's sentence.
     *
     * @param  string  $link  The link of the page that shows it.
     * @param  ?int  $seat  The seat's place, counted from one, where the confirmation tells of several; null otherwise.
     */
    public static function sentence(#[\SensitiveParameter] string $link, ?int $seat = null): string
    {
        return self::WORDS.($seat === null ? '' : ", seat {$seat}").': '.$link;
    }
}
