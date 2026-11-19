<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\MailingListPublic;
use App\Support\Admin\FormFaults;

/**
 * What the card a visitor joins a mailing list from draws (docs/design.md MSG-3,
 * `public/lists/joinCard.blade.php`), on the visitor's home and on its own page ({@see ShowListJoin}): the
 * lists open to the public as listPublicMailingLists answered them, which one is chosen, the form's
 * idempotency key, the page the press comes back to, and whether the last press asked for the email that
 * confirms, which draws the card as the one sentence {@see self::SENT}. Built by {@see JoinCards}.
 */
final readonly class JoinCard
{
    /** The card's id on its page, which a press redraws in place. */
    public const string PART = 'listJoin';

    /** The form's name on its page, for a refusal drawn under its field. */
    public const string FORM = 'listJoin';

    /** The field of the email address, as requestListSubscription names it. */
    public const string ADDRESS = 'address';

    /** The field of the list chosen. */
    public const string LIST = 'list';

    /** The field that names the page the press came from: {@see self::FROM_HOME} or {@see self::FROM_PAGE}. */
    public const string FROM = 'from';

    /** The press came from the visitor's home. */
    public const string FROM_HOME = 'home';

    /** The press came from the page of its own, `/lists/join`. */
    public const string FROM_PAGE = 'page';

    /** The card's title where several lists may be joined. */
    public const string SEVERAL = 'Join a mailing list';

    /** What the card says once the email that confirms was asked for, the same for any address (SEC-16). */
    public const string SENT = 'Check your email. Open the link in it to confirm.';

    /**
     * @param  list<MailingListPublic>  $lists  The lists open to the public, as the server orders them; empty
     *                                          only where the email was asked for and the lists could then
     *                                          not be read.
     * @param  ?string  $chosen  The id of the list chosen, from the press refused or the page's address; null for none.
     * @param  string  $key  The form's idempotency key.
     * @param  string  $from  The page the press comes back to: {@see self::FROM_HOME} or {@see self::FROM_PAGE}.
     * @param  bool  $sent  Whether the last press asked for the email that confirms.
     * @param  FormFaults  $faults  What the last press left: the refusal of the form, drawn under its field.
     */
    public function __construct(
        public array $lists,
        public ?string $chosen,
        public string $key,
        public string $from,
        public bool $sent,
        public FormFaults $faults,
    ) {}

    /**
     * The one list the card is for, where only one is open to the public.
     *
     * @return ?MailingListPublic Null where there are several, or none.
     */
    public function only(): ?MailingListPublic
    {
        return count($this->lists) === 1 ? $this->lists[0] : null;
    }

    /**
     * The card's title: the one list's name, or {@see self::SEVERAL}.
     */
    public function title(): string
    {
        return $this->only()->name ?? self::SEVERAL;
    }
}
