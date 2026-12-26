<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use App\Support\Ids;
use Tests\Support\ContractAnswers as Contract;

/**
 * Answers of the API as the contract describes them (api/openapi.json), for the admin screens'
 * tests to script into the fake transport: each a schema with every field it requires, and the values a
 * test cares about given by name. Ids are of the contract's shape, {@see Ids::LENGTH} letters and digits.
 */
final class ContractAnswers
{
    /** A moment as the API writes one. */
    public const string MOMENT = '2030-01-15T09:30:00Z';

    /** The address of a person's picture as the API gives it (`photoUrl`), which the frontend draws at its own address for pictures. */
    public const string PHOTO_URL = 'https://server.example.org/api/v1/people/Ph0to001/photo?v=0123456789abcdef';

    /**
     * An id of the contract's shape, made from a word so a test can read it.
     *
     * A word not longer than an id is padded to its length; a longer one keeps its first three letters and is
     * made up with a hash of it, so two words give two ids.
     *
     * @param  string  $word  Letters and digits.
     * @param  string  $pad  What a short word is padded with.
     */
    public static function id(string $word, string $pad = 'x'): string
    {
        return strlen($word) <= Ids::LENGTH ? str_pad($word, Ids::LENGTH, $pad) : substr($word, 0, 3).substr(md5($word), 0, Ids::LENGTH - 3);
    }

    /**
     * A refusal.
     *
     * @param  string  $code  The refusal code.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  Each field at fault.
     * @param  ?string  $permission  For `permissionMissing`, the key of the permission that was missing.
     * @return array<string, mixed>
     */
    public static function refusal(string $code, string $message = 'The member system refused this.', array $fields = [], ?string $permission = null): array
    {
        $error = ['code' => $code, 'message' => $message, 'devMessage' => 'A developer\'s message the page never shows.', 'fields' => (object) $fields];

        return ['error' => $permission === null ? $error : $error + ['permission' => $permission]];
    }

    /**
     * A list, as every list operation answers.
     *
     * @param  list<array<string, mixed>>  $items  The items.
     * @param  ?string  $nextCursor  The next page's cursor; null on the last.
     * @return array<string, mixed>
     */
    public static function list(array $items, ?string $nextCursor = null): array
    {
        return ['items' => $items, 'previousCursor' => null, 'nextCursor' => $nextCursor];
    }

    /**
     * The token in use.
     *
     * @param  string  $personId  Whose it is.
     * @param  string  $signInSessionId  Its sign-in session.
     * @param  list<string>  $grantedPermissions  The permission keys the person holds.
     * @param  string  $name  The person's name.
     * @param  ?string  $signInAddress  The address they sign in with.
     * @return array<string, mixed>
     */
    public static function currentToken(string $personId, string $signInSessionId, array $grantedPermissions = [], string $name = 'Sample Person', ?string $signInAddress = 'sample.person@example.org'): array
    {
        return [
            'etag' => '"r47c0d66199f4af8b686320d2c52e67c2"',
            'person' => ['id' => $personId, 'etag' => '"rf9990e272ca6b314b8bf7419e423ec96"', 'name' => $name], 'signInAddress' => $signInAddress, 'grantedPermissions' => $grantedPermissions, 'clientId' => self::id('frontendClient'), 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => self::MOMENT, 'expiresAt' => '2030-01-15T09:45:00Z', 'signInSessionId' => $signInSessionId,
            'factors' => [['factor' => 'password', 'provenAt' => self::MOMENT]], 'rolePowersLive' => true, 'rolePowersUntil' => '2030-01-15T21:30:00Z', 'teaching' => false, 'schedulesSessions' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ];
    }

    /**
     * The organization.
     *
     * @param  string  $timeZone  Its time zone.
     * @param  ?array<string, mixed>  $logo  Its logo, as {@see organizationLogo()} gives one; null for none, when the answer leaves it out.
     * @return array<string, mixed>
     */
    public static function organization(string $timeZone = 'UTC', ?array $logo = null): array
    {
        return ['etag' => '"rb36256bb19f2b1e77cf3bdcec0b07999"', 'name' => 'Sample organization', 'timeZone' => $timeZone, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization', ...($logo === null ? [] : ['logo' => $logo])];
    }

    /**
     * The challenge of a sign-in with a passkey alone, as `beginPasskeySignIn` answers it: the options of the
     * browser's passkey call, allowing every passkey and requiring user verification.
     *
     * @return array<string, mixed>
     */
    public static function passkeySignInChallenge(): array
    {
        return ['passkeyOptions' => ['challenge' => 'c2FtcGxlU2lnbkluQ2hhbGxlbmdl', 'timeout' => 60000, 'rpId' => 'localhost', 'allowCredentials' => [], 'userVerification' => 'required']];
    }

    /**
     * The organization's logo, as the organization's answer names it: a PNG four times as wide as it is tall.
     *
     * @return array<string, mixed>
     */
    public static function organizationLogo(): array
    {
        return ['id' => self::id('logo'), 'etag' => '"re2ce2044347d04345d4f7f826475b58d"', 'type' => 'png', 'sizeBytes' => 2048, 'width' => 320, 'height' => 80];
    }

    /**
     * One thing a person may do.
     *
     * @param  string  $permission  Its key.
     * @return array<string, mixed>
     */
    public static function personPermission(string $permission): array
    {
        return ['etag' => '"rb227aead50e0b8003a5f9e98cf2afb3e"', 'permission' => $permission, 'roles' => [self::roleSummary('systemAdmin', 'System admin')], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => false];
    }

    /**
     * A role named in passing.
     *
     * @return array<string, string>
     */
    public static function roleSummary(string $word, string $name): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'name' => $name];
    }

    /**
     * A person named in passing.
     *
     * @return array<string, string>
     */
    public static function personSummary(string $word, string $name): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'name' => $name];
    }

    /**
     * A role.
     *
     * @param  list<string>  $permissions  The single permissions it holds, by key.
     * @return array<string, mixed>
     */
    public static function role(string $word, string $name, array $permissions = []): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'name' => $name, 'permissions' => $permissions, 'needsCertifications' => [], 'createdAt' => self::MOMENT, 'updatedAt' => self::MOMENT];
    }

    /**
     * A row of the catalogue of permissions, as `listPermissions` answers it, from the contract's own
     * catalogue (`x-catalogues.permissions`).
     *
     * @param  string  $key  The permission's key.
     * @return array<string, mixed>
     *
     * @throws \LogicException When the catalogue has no such permission.
     */
    public static function permission(string $key): array
    {
        $entry = Contract::catalogue('permissions')[$key] ?? null;
        if (! is_array($entry)) {
            throw new \LogicException("The catalogue of permissions has no {$key}.");
        }
        if (is_array($entry['builtInFor'] ?? null)) {
            $entry['builtInFor'] = array_map(static fn (mixed $holder): mixed => is_string($holder) ? ['name' => $holder] : $holder, $entry['builtInFor']);
        }

        return ['key' => $key, 'etag' => '"r903496693cabc562e0e995f642387805"', ...$entry];
    }

    /**
     * The whole catalogue of permissions, as `listPermissions` answers it, from the contract's own.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogue(): array
    {
        return array_map(self::permission(...), array_map(strval(...), array_keys(Contract::catalogue('permissions'))));
    }

    /**
     * One person's holding of a role.
     *
     * @return array<string, mixed>
     */
    public static function roleGrant(string $word, string $personWord, string $personName, string $roleWord, string $roleName, ?string $endsAt = null, ?string $lastUsedAt = null): array
    {
        return [
            'id' => self::id($word),
            'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'person' => self::personSummary($personWord, $personName), 'role' => self::roleSummary($roleWord, $roleName),
            'grantedByPersonId' => self::id('giver'), 'grantedAt' => self::MOMENT, 'endsAt' => $endsAt, 'lastUsedAt' => $lastUsedAt, 'limit' => null, 'state' => 'counting', 'unmetNeeds' => [], 'stopsOn' => null,
            'grantedBy' => null, 'stopsOnCertifications' => [],
        ];
    }

    /**
     * A person, as a list of people answers one.
     *
     * @return array<string, mixed>
     */
    public static function person(string $word, string $name): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'displayName' => $name];
    }

    /**
     * An agreement, a document that must be signed, as readDocument answers it to a person who reads it
     * as everyone does: for everyone, with no file, at its current version.
     *
     * @param  string  $word  The word its id is made from.
     * @param  int  $version  The number of its current version.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    public static function agreement(string $word, int $version, array $fields = []): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'title' => 'Liability waiver', 'description' => '', 'version' => $version, 'changedAt' => self::MOMENT, 'audience' => null, 'inMenu' => false,
            'signing' => ['requiredFor' => [], 'holdsMembershipsFrom' => null, 'signatureLifetimeDays' => null, 'holding' => false], 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true],
            'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null, 'files' => [], ...$fields];
    }

    /**
     * A version of an agreement, as readDocumentVersion answers it to a person who reads it as everyone
     * does, and so is not told who made it.
     *
     * @param  string  $word  The word its document's id is made from.
     * @param  int  $number  Its number.
     * @param  string  $body  Its text, exactly as it was typed.
     * @param  string  $bodyFormat  How it is drawn: `plain`, as typed, or `marks`.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    public static function agreementVersion(string $word, int $number, string $body, string $bodyFormat = 'plain', array $fields = []): array
    {
        return ['etag' => '"rfd08f59e6c8662997f6e5e79d1ee00fe"', 'documentId' => self::id($word), 'number' => $number, 'title' => 'Liability waiver', 'body' => $body, 'bodyFormat' => $bodyFormat, 'linkUrl' => null, 'pdf' => null, 'files' => [],
            'signAgainBy' => null, 'createdAt' => self::MOMENT, ...$fields];
    }

    /**
     * An integration key.
     *
     * @param  list<string>  $permissions  What it holds.
     * @return array<string, mixed>
     */
    public static function integrationKey(string $word, string $name, array $permissions = ['system.callerAddress.state'], ?string $revokedAt = null, bool $quiet = false): array
    {
        return [
            'id' => self::id($word),
            'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'publicId' => 'pub'.$word, 'name' => $name, 'permissions' => $permissions, 'expiresAt' => null,
            'madeBy' => ['id' => self::id('maker'), 'etag' => '"rbc7728fec6d4bcc124382497d8cb5c91"', 'name' => 'Sample Maker'], 'createdAt' => self::MOMENT, 'lastUsedAt' => null, 'heartbeatIntervalSeconds' => null,
            'quiet' => $quiet, 'revokedAt' => $revokedAt, 'state' => $revokedAt === null ? 'working' : 'revoked',
            'type' => $permissions === ['system.callerAddress.state'] ? 'frontend' : 'general',
            'grantedPermissions' => $revokedAt === null ? $permissions : [], 'outlivesMaker' => false, 'unusualUses' => [],
            'firstParty' => false, 'clientId' => null, 'clientName' => null, 'clientVersion' => null, 'allowedNetworks' => null, 'hardware' => null,
        ];
    }

    /**
     * A client.
     *
     * @param  list<string>  $returnUrls  Where it may send people back to.
     * @return array<string, mixed>
     */
    public static function client(string $word, string $name, array $returnUrls = ['https://app.example.org/signedIn']): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'name' => $name, 'redirectUris' => $returnUrls, 'createdAt' => self::MOMENT, 'updatedAt' => self::MOMENT];
    }

    /**
     * A sign-in session.
     *
     * @return array<string, mixed>
     */
    public static function signInSession(string $word, string $device, bool $current = false): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'device' => $device, 'firstSeenAt' => self::MOMENT, 'lastUsedAt' => self::MOMENT, 'current' => $current];
    }

    /**
     * A personal token.
     *
     * @param  ?array<string, string>  $person  Whose it is, as a person's summary; a sample member when not given.
     * @return array<string, mixed>
     */
    public static function personalToken(string $word, string $name, ?array $person = null): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'person' => $person ?? self::personSummary('tokenHolder', 'Example Member'), 'name' => $name, 'createdAt' => self::MOMENT, 'lastUsedAt' => null, 'expiresAt' => '2030-04-15T09:30:00Z', 'scopes' => ['everything']];
    }

    /**
     * What a person may choose for a personal token, as `listPersonalTokenScopes` answers it: everything,
     * then reading and changing each area, then the admin work, each usable but those named.
     *
     * @param  list<string>  $unusable  The values the person could not use now.
     * @return array<string, mixed>
     */
    public static function personalTokenScopes(array $unusable = []): array
    {
        $meanings = [
            'members' => 'people, their memberships, households and agreements',
            'money' => 'payments, invoices, refunds and what is owed',
            'events' => 'the calendar, sessions and registrations',
            'certifications' => 'who is signed off on what',
            'access' => 'doors, tools, readers and credentials',
            'messages' => 'notifications, mailing lists and chat accounts',
            'reports' => 'the reports and the exports',
            'system' => 'roles, settings, keys, plugins and the running of the system',
        ];
        $items = [['etag' => '"rf13c516d709acdbfa261c86906fefe27"', 'scope' => 'everything', 'area' => null, 'changes' => true, 'usable' => true, 'meaning' => 'Everything the person may do.']];
        foreach ($meanings as $area => $meaning) {
            $items[] = ['etag' => '"r70534ed24d1a2e09e265ddc8faa33a5d"', 'scope' => $area.'Read', 'area' => $area, 'changes' => false, 'usable' => ! in_array($area.'Read', $unusable, true), 'meaning' => 'Read '.$meaning.', as far as the person may.'];
            $items[] = ['etag' => '"rf4073099f38829bdd3f920cdc1f058c0"', 'scope' => $area.'Change', 'area' => $area, 'changes' => true, 'usable' => ! in_array($area.'Change', $unusable, true), 'meaning' => 'Read and change '.$meaning.', as far as the person may.'];
        }
        $items[] = ['etag' => '"rda8b6a99472ead2aa480fbec0fb2edc2"', 'scope' => 'rolePowers', 'area' => null, 'changes' => true, 'usable' => ! in_array('rolePowers', $unusable, true), 'meaning' => 'Use what the person\'s roles give, in the areas the token is also given.'];

        return self::list($items);
    }

    /**
     * A source or target over a limit now.
     *
     * @return array<string, mixed>
     */
    public static function rateLimitHit(string $rateLimitClass, string $subject): array
    {
        return ['etag' => '"r926912104be7f83905e4960861dd410a"', 'rateLimitClass' => $rateLimitClass, 'countedBy' => 'address', 'subject' => $subject, 'limitedSince' => self::MOMENT, 'waitSeconds' => 42];
    }

    /**
     * A blocked address or range.
     *
     * @return array<string, mixed>
     */
    public static function blockedAddress(string $word, string $range, string $reason): array
    {
        return ['id' => self::id($word), 'etag' => '"rbe701ba0d5e06b83a2dac5f435fad6dd"', 'range' => $range, 'reason' => $reason, 'blockedByPersonId' => self::id('blocker'), 'createdAt' => self::MOMENT, 'endsAt' => null];
    }

    /** The sentence a begun reauthentication says what is about to be done in. */
    public const string REAUTHENTICATION_ACTION = 'Make a role, with the permissions chosen.';

    /**
     * A reauthentication begun for the dialog (`beginReauthentication`).
     *
     * @param  list<string>  $ways  The ways it offers.
     * @param  bool  $passwordInUse  Whether it also asks the password in use.
     * @param  ?array<string, mixed>  $passkeyOptions  The passkey's challenge, where a passkey is a way.
     * @param  bool  $elsewhere  Whether the person's passkeys all belong to another address.
     * @return array<string, mixed>
     */
    public static function begunReauthentication(array $ways = ['authenticatorCode', 'recoveryCode'], bool $passwordInUse = false, ?array $passkeyOptions = null, bool $elsewhere = false): array
    {
        return [
            'id' => self::id('reauthentication'),
            'etag' => '"rfe49d9c50eb5fdcd0cb87f9d930ec119"',
            'action' => self::REAUTHENTICATION_ACTION,
            'records' => [],
            'ways' => $ways,
            'passwordInUse' => $passwordInUse,
            'passkeyOptions' => $passkeyOptions,
            'elsewhere' => $elsewhere,
            'expiresAt' => '2030-01-15T09:40:00Z',
        ];
    }

    /**
     * What giving the second factor again begins with (`beginSecondFactorAgain`).
     *
     * @param  string  $state  `ask` or `setUpDue`.
     * @param  list<string>  $ways  The ways it offers.
     * @return array<string, mixed>
     */
    public static function secondFactorAgain(string $state = 'ask', array $ways = ['authenticatorCode', 'recoveryCode']): array
    {
        return ['state' => $state, 'ways' => $state === 'ask' ? $ways : [], 'passkeyOptions' => null, 'elsewhere' => false];
    }
}
