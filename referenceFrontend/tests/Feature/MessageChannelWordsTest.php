<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A message that goes by the person's own choice of channels is said to go on the channels they chose,
 * never to be emailed (docs/design.md section 4, channel; NTF-3). Every template is compiled as Blade
 * compiles it, so its comments fall away, and every class of the frontend but the generated client is read
 * as PHP reads it, so its comments fall away. What is left is the text of the pages and every string a
 * page can show, and none of it says that a message is emailed, mailed, sent by email or in an email,
 * except where the message is email alone, which this test names by file and by the words drawn there: a
 * sign-in, reset or set-up link sent to an address, the confirmation of an address, a mailing list, which
 * is email by definition (MSG-3), the notices that go by email to both of a person's addresses (NTF-9),
 * what a visitor with no account is sent at the address they typed (EVT-4), a signature request's email way
 * (AGR-6), an announcement or a broadcast whose author ticked email, the message to a class, which goes
 * by email (EVT-11), a chat account found by its email address (SLK-2), and the kit's samples. A word
 * that names the address itself, as "Email" or "Sign-in email", is not a message said to be emailed, and
 * is not read.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class MessageChannelWordsTest extends TestCase
{
    /** Words that say a message is emailed: emailed, e-mail, mailed, by email, an email, our emails, email them, to your email. */
    private const string EMAILED = '/\b(?:e-?mailed\b|e-mails?\b|(?<![\w-])mailed\b|by e-?mail\b|(?:an|one|our) e-?mails?\b(?! address)|the e-?mails? (?:we|that|with)\b|e-?mails? (?:me|you|them|him|her|everyone|each|every)\b|to (?:your|their) e-?mail\b(?! address))/i';

    /** A string that is a name of code: one word or dotted path, starting with a small letter. */
    private const string CODE_NAME = '/^[a-z][A-Za-z0-9_.\[\]]*$/';

    /**
     * Where a page truly says email alone, by the file's path from the frontend's folder: true for every
     * string of the file, or the words drawn there that may say it.
     *
     * @var array<string, true|list<string>>
     */
    private const array EMAIL_ALONE = [
        // Sign-in, reset, set-up and reauthentication links, sent to an address (SEC-20, SEC-32, MEM-2).
        'resources/views/signIn/form.blade.php' => true,
        'resources/views/components/confirm-dialog.blade.php' => true,
        'resources/views/portal/signInSecurity/reauthenticationLink.blade.php' => true,
        'resources/views/portal/signInSecurity/reauthentication.blade.php' => true,
        'app/Http/Controllers/Portal/SignInSecurity/SendReauthenticationLink.php' => true,
        'app/Http/Controllers/Public/MembershipInvitation/AnswerMembershipInvitation.php' => true,
        'resources/views/public/join/notHere.blade.php' => true,
        'resources/views/public/join/purchase.blade.php' => ['the email we'],
        'resources/views/admin/audit/index.blade.php' => true,
        // A visitor with no account, at the address they typed: the confirmation and the place on a waiting list (EVT-4).
        'app/Http/Controllers/Public/Events/NonmemberSide.php' => true,
        'app/Http/Controllers/Public/Waitlist/ShowWaitlistPlace.php' => true,
        'resources/views/kit/registerParts.blade.php' => true,
        'resources/views/kit/sketches/visitorPanel.blade.php' => true,
        // A mailing list, email by definition (MSG-3).
        'resources/views/portal/lists/show.blade.php' => true,
        'resources/views/public/lists/manage.blade.php' => true,
        'resources/views/public/lists/confirm.blade.php' => true,
        'resources/views/admin/mailingLists/fields.blade.php' => true,
        'resources/views/kit/sketches/visitorHome.blade.php' => true,
        // The notices that go by email to both of a person's addresses (NTF-9).
        'resources/views/portal/notifications/show.blade.php' => ['by email'],
        // A chat account found by its email address (SLK-2).
        'resources/views/admin/people/channelsCard.blade.php' => ['by email'],
        // A signature request's email way: a link sent to an address (AGR-6).
        'app/Support/Portal/TeachingCardTour.php' => ['email them', 'to their email'],
        // An announcement or a broadcast whose author ticked email (MSG-12, MSG-4).
        'app/Http/Controllers/Admin/Announcements/AnnouncementWords.php' => ['by email'],
        'resources/views/admin/broadcasts/index.blade.php' => ['by email'],
        'app/Http/Controllers/Admin/Broadcasts/BroadcastWords.php' => ['by email'],
        // The message to a class, which goes by email (EVT-11).
        'resources/views/portal/teaching/message.blade.php' => ['by email'],
        // The kit's samples: a choice of how to be reached, and a person's note of it.
        'resources/views/kit/groups/forms.blade.php' => ['by email'],
        'resources/views/kit/groups/lists.blade.php' => ['by email'],
    ];

    public function test_no_page_says_a_message_is_emailed_where_it_goes_on_the_channels_chosen(): void
    {
        $found = [];
        foreach ($this->files() as $path => $php) {
            $allowed = self::EMAIL_ALONE[$path] ?? [];
            if ($allowed === true) {
                continue;
            }
            foreach ($this->readable($php) as [$line, $text]) {
                if (preg_match_all(self::EMAILED, $text, $matches) < 1) {
                    continue;
                }
                $left = array_filter($matches[0], static fn (string $said): bool => ! in_array(mb_strtolower($said), array_map(mb_strtolower(...), $allowed), true));
                if ($left !== []) {
                    $found[] = $path.':'.$line.': '.trim($text);
                }
            }
        }

        $this->assertSame([], $found, 'Each of these says a message is emailed. Say it is sent on the channels they chose, or, where it truly is email alone, name it in EMAIL_ALONE.');
    }

    public function test_the_check_finds_a_message_said_to_be_emailed_and_passes_an_address(): void
    {
        $blade = $this->app->make(BladeCompiler::class);
        $said = $this->said($blade->compileString(<<<'BLADE'
            <p>Your answer is emailed to the instructor.</p>
            @php($line = 'They get a link by email.')
            <x-alert>We sent you an email.</x-alert>
            BLADE));
        $address = $this->said($blade->compileString(<<<'BLADE'
            {{-- The person is emailed. --}}
            <dt>Sign-in email</dt>
            <x-field field="email" label="Email address" type="email" />
            <x-status>Email not confirmed</x-status>
            <p>Sent on their channels.</p>
            BLADE));

        $this->assertSame(['<p>Your answer is emailed to the instructor.</p>', 'They get a link by email.', 'We sent you an email.'], $said);
        $this->assertSame([], $address, 'An address, a field and a comment say no message is emailed.');
        $this->assertArrayHasKey('resources/views/portal/teaching/message.blade.php', $this->files(), 'The walk finds the templates there are.');
        foreach (array_keys(self::EMAIL_ALONE) as $named) {
            $this->assertArrayHasKey($named, $this->files(), 'A file named as saying email alone is there.');
        }
    }

    /**
     * The pieces of compiled PHP that say a message is emailed, each trimmed, once each.
     *
     * @param  string  $php  The PHP.
     * @return list<string>
     */
    private function said(string $php): array
    {
        $texts = array_map(static fn (array $read): string => trim($read[1]), $this->readable($php));

        return array_values(array_unique(array_filter($texts, static fn (string $text): bool => preg_match(self::EMAILED, $text) === 1)));
    }

    /**
     * Every template, compiled, and every class of the frontend but the generated client, by its path
     * from the frontend's folder.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $blade = $this->app->make(BladeCompiler::class);
        $files = [];
        foreach (['resources/views', 'app'] as $folder) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS));
            foreach ($walk as $file) {
                if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }
                $path = substr($file->getPathname(), strlen(base_path()) + 1);
                if (str_starts_with($path, 'app/ApiClient/')) {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                $files[$path] = str_ends_with($path, '.blade.php') ? $blade->compileString($source) : $source;
            }
        }

        return $files;
    }

    /**
     * The pieces of PHP that a page can draw, each with its line: the text outside PHP, and each string
     * that is not a name of code.
     *
     * @param  string  $php  The PHP, a compiled template or a class.
     * @return list<array{int, string}>
     */
    private function readable(string $php): array
    {
        $read = [];
        foreach (\PhpToken::tokenize($php) as $token) {
            if ($token->is(T_INLINE_HTML)) {
                $read[] = [$token->line, $token->text];
            } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $text = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
                if (preg_match(self::CODE_NAME, $text) !== 1) {
                    $read[] = [$token->line, $text];
                }
            }
        }

        return $read;
    }
}
