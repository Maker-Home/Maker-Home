<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Enums\Integrations\Capability;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Enums\System\LogLevel;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Notifications\TextSettings;
use App\Support\PublicId;
use App\Support\SettingDeclaration;

/**
 * The settings of the system part (OPS-9, LOG-4, LOG-5, LOG-6, SLK-8, SEC-31, POR-18): what
 * the organization calls itself and how it counts time and money, the headline of its public home and the
 * line under it, its reasons to join, where a security problem is reported, the
 * stored log's level and how long it is kept, the address of the frontend people open from a message, and
 * where an error's alert is posted and how often one fault is.
 *
 * Nothing about the organization is a default: a fresh install has a plain placeholder for its name, the
 * zone of UTC, and the currency code ISO 4217 keeps for no currency, until a system admin sets them.
 */
final class SystemSettings
{
    /** What the organization calls itself. */
    public const string ORGANIZATION_NAME = 'organizationName';

    /** The name until it is set: a placeholder that names nobody. */
    public const string DEFAULT_ORGANIZATION_NAME = 'Organization name';

    /** The IANA time zone times are shown in. */
    public const string ORGANIZATION_TIME_ZONE = 'organizationTimeZone';

    /** The zone until it is set. */
    public const string DEFAULT_ORGANIZATION_TIME_ZONE = 'Etc/UTC';

    /** The ISO 4217 code money is counted in. */
    public const string ORGANIZATION_CURRENCY = 'organizationCurrency';

    /** The code until it is set: ISO 4217's code for no currency. */
    public const string DEFAULT_ORGANIZATION_CURRENCY = 'XXX';

    /** Why the currency is not changed: money is on file, and each amount keeps the currency it was made in. */
    public const string CURRENCY_FIXED = 'You can\'t change the currency once money is on file.';

    /** The lowest level the stored log keeps (LOG-4). */
    public const string STORED_LOG_LEVEL = 'storedLogLevel';

    /** The stored log's level until it is set. */
    public const string DEFAULT_STORED_LOG_LEVEL = 'info';

    /** How many days a stored log line is kept (LOG-6). */
    public const string STORED_LOG_KEEP_DAYS = 'storedLogKeepDays';

    /** The days kept until it is set: long enough to look into what is reported weeks later. */
    public const int DEFAULT_STORED_LOG_KEEP_DAYS = 90;

    /**
     * The seconds since the scheduler last started a run, past which the health address answers failing
     * (OPS-4, OPS-10): a job runs every minute, so a scheduler quiet for longer has stopped.
     */
    public const string HEALTH_SCHEDULER_QUIET_SECONDS = 'healthSchedulerQuietSeconds';

    /** Its default: five minutes. */
    public const int DEFAULT_HEALTH_SCHEDULER_QUIET_SECONDS = 300;

    /**
     * The seconds a job may wait on the queue, due and taken by no worker, past which the health address
     * answers failing (OPS-4, OPS-10): no worker is taking work.
     */
    public const string HEALTH_WORKER_WAIT_SECONDS = 'healthWorkerWaitSeconds';

    /** Its default: five minutes. */
    public const int DEFAULT_HEALTH_WORKER_WAIT_SECONDS = 300;

    /** The fewest seconds either health setting may be: a minute, the scheduler's tick. */
    private const int LEAST_HEALTH_SECONDS = 60;

    /** The id of the message transport an error's alert is posted at (LOG-5); empty for no alert. */
    public const string ALERT_TRANSPORT = 'alertTransport';

    /** The destination at that transport an error's alert is posted to, by the transport's own name for it. */
    public const string ALERT_DESTINATION = 'alertDestination';

    /** The seconds in which one fault is posted once as an alert, by every process together (LOG-5). */
    public const string ALERT_REPEAT_SECONDS = 'alertRepeatSeconds';

    /** Its default: a quarter of an hour. */
    public const int DEFAULT_ALERT_REPEAT_SECONDS = 900;

    /** The fewest seconds it may be: a minute, so one fault cannot be posted every request. */
    public const int LEAST_ALERT_REPEAT_SECONDS = 60;

    /** The most seconds it may be: a day, so a slip of a digit cannot silence a repeated fault for good. */
    public const int MOST_ALERT_REPEAT_SECONDS = 86400;

    /** Where a problem with the system's security is reported (SEC-31): an email address or an https address. */
    public const string SECURITY_CONTACT = 'securityContact';

    /** The contact until it is set: none, and nothing is published. */
    public const string DEFAULT_SECURITY_CONTACT = '';

    /**
     * The headline of the organization's public home: one line in its own words, the first a visitor
     * reads; empty while none is set, and the home then shows the organization's name.
     */
    public const string ORGANIZATION_HEADLINE = 'organizationHeadline';

    /**
     * The line under the headline of the organization's public home: one line in its own words that says
     * what it is; empty while none is set, and the home then shows the system's own sentence.
     */
    public const string ORGANIZATION_INTRODUCTION = 'organizationIntroduction';

    /**
     * The organization's postal address, which every broadcast by email ends with (MSG-5): its lines as they
     * are written on an envelope; empty while none is set, and no broadcast goes by email until it is.
     */
    public const string ORGANIZATION_POSTAL_ADDRESS = 'organizationPostalAddress';

    /**
     * The organization's reasons to join, in its own words (POR-18): plain text of a few lines, each ended
     * by a line feed, which a person who is not signed in reads beside the sign-in when they open something
     * for members; empty while none is set, and that side then shows the way to joining alone.
     */
    public const string ORGANIZATION_REASONS_TO_JOIN = 'organizationReasonsToJoin';

    /** The longest reasons to join: as long as the longest words of a text setting ({@see TextSettings::MOST_CHARACTERS}). */
    public const int REASONS_TO_JOIN_MAX_LENGTH = 1000;

    /**
     * What the organization says of teaching there, in its own words (POR-12, EVT-41): Markdown, the subset a
     * program's description is written in ({@see DocumentText::DESCRIPTION_MARKDOWN}), of at most a
     * description's length ({@see ProgramFields::DESCRIPTION_MAX}), which a person who teaches nothing reads
     * on the Teaching page; empty while none is set.
     */
    public const string ORGANIZATION_ABOUT_TEACHING = 'organizationAboutTeaching';

    /**
     * What the organization says of membership, in its own words (MEM-4): Markdown, the subset a program's
     * description is written in ({@see DocumentText::DESCRIPTION_MARKDOWN}), of at most a description's length
     * ({@see ProgramFields::DESCRIPTION_MAX}), which a visitor reads on the Become a member page, under how
     * joining works; empty while none is set.
     */
    public const string ORGANIZATION_ABOUT_MEMBERSHIP = 'organizationAboutMembership';

    /** The longest postal address. */
    public const int POSTAL_ADDRESS_MAX_LENGTH = 500;

    /** The most lines a postal address has. */
    public const int POSTAL_ADDRESS_MOST_LINES = 6;

    /** The longest headline. */
    public const int HEADLINE_MAX_LENGTH = 120;

    /** The longest line under the headline. */
    public const int INTRODUCTION_MAX_LENGTH = 240;

    /** The longest security contact. */
    private const int CONTACT_MAX_LENGTH = 500;

    /** The longest name an organization is given. */
    private const int NAME_MAX_LENGTH = 200;

    /**
     * The group of the admin screens a setting of the part is listed under: what the organization calls
     * itself and says of itself is how it runs, and every other setting of the part is how the system runs.
     *
     * @param  string  $name  The setting's name.
     */
    public static function groupOf(string $name): SettingGroup
    {
        return str_starts_with($name, 'organization') ? SettingGroup::OpsSettings : SettingGroup::SysSettings;
    }

    /**
     * Every setting of the part, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::ORGANIZATION_NAME, SettingType::Text, self::DEFAULT_ORGANIZATION_NAME),
            new SettingDeclaration(self::ORGANIZATION_TIME_ZONE, SettingType::Text, self::DEFAULT_ORGANIZATION_TIME_ZONE),
            new SettingDeclaration(self::ORGANIZATION_CURRENCY, SettingType::Text, self::DEFAULT_ORGANIZATION_CURRENCY),
            new SettingDeclaration(self::ORGANIZATION_HEADLINE, SettingType::Text, ''),
            new SettingDeclaration(self::ORGANIZATION_INTRODUCTION, SettingType::Text, ''),
            new SettingDeclaration(self::ORGANIZATION_POSTAL_ADDRESS, SettingType::Text, ''),
            new SettingDeclaration(self::ORGANIZATION_REASONS_TO_JOIN, SettingType::Text, ''),
            new SettingDeclaration(self::ORGANIZATION_ABOUT_TEACHING, SettingType::Text, ''),
            new SettingDeclaration(self::ORGANIZATION_ABOUT_MEMBERSHIP, SettingType::Text, ''),
            new SettingDeclaration(self::SECURITY_CONTACT, SettingType::Text, self::DEFAULT_SECURITY_CONTACT),
            new SettingDeclaration(self::STORED_LOG_LEVEL, SettingType::Text, self::DEFAULT_STORED_LOG_LEVEL),
            new SettingDeclaration(self::STORED_LOG_KEEP_DAYS, SettingType::Integer, self::DEFAULT_STORED_LOG_KEEP_DAYS),
            new SettingDeclaration(self::HEALTH_SCHEDULER_QUIET_SECONDS, SettingType::Integer, self::DEFAULT_HEALTH_SCHEDULER_QUIET_SECONDS),
            new SettingDeclaration(self::HEALTH_WORKER_WAIT_SECONDS, SettingType::Integer, self::DEFAULT_HEALTH_WORKER_WAIT_SECONDS),
            new SettingDeclaration(self::ALERT_TRANSPORT, SettingType::Text, '', pluginCapability: Capability::MessageTransportInterface),
            new SettingDeclaration(self::ALERT_DESTINATION, SettingType::Text, '', transportSetting: self::ALERT_TRANSPORT),
            new SettingDeclaration(self::ALERT_REPEAT_SECONDS, SettingType::Integer, self::DEFAULT_ALERT_REPEAT_SECONDS),
        ];
    }

    /**
     * What each setting must be beyond its type, by name: given a value, what is wrong with it, or null.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::ORGANIZATION_NAME => static fn (string|int|bool|array $name): ?string => is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::NAME_MAX_LENGTH
                ? null : 'A name is from 1 to '.self::NAME_MAX_LENGTH.' characters.',
            self::ORGANIZATION_TIME_ZONE => static fn (string|int|bool|array $zone): ?string => in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)
                ? null : 'This is not an IANA time zone, such as America/New_York.',
            self::ORGANIZATION_CURRENCY => static fn (string|int|bool|array $code): ?string => is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1
                ? null : 'A currency is its three-letter ISO 4217 code, such as USD.',
            self::ORGANIZATION_HEADLINE => static fn (string|int|bool|array $headline): ?string => self::isOneLine($headline, self::HEADLINE_MAX_LENGTH)
                ? null : 'A headline is one line of at most '.self::HEADLINE_MAX_LENGTH.' characters, or empty.',
            self::ORGANIZATION_INTRODUCTION => static fn (string|int|bool|array $introduction): ?string => self::isOneLine($introduction, self::INTRODUCTION_MAX_LENGTH)
                ? null : 'The line under the headline is one line of at most '.self::INTRODUCTION_MAX_LENGTH.' characters, or empty.',
            self::ORGANIZATION_POSTAL_ADDRESS => static fn (string|int|bool|array $address): ?string => self::isPostalAddress($address)
                ? null : 'A postal address is up to '.self::POSTAL_ADDRESS_MOST_LINES.' lines of at most '.self::POSTAL_ADDRESS_MAX_LENGTH.' characters in all, or empty.',
            self::ORGANIZATION_REASONS_TO_JOIN => static fn (string|int|bool|array $reasons): ?string => self::isPlainLines($reasons, self::REASONS_TO_JOIN_MAX_LENGTH)
                ? null : 'The reasons to join are plain text of at most '.self::REASONS_TO_JOIN_MAX_LENGTH.' characters, or empty.',
            self::ORGANIZATION_ABOUT_TEACHING => static fn (string|int|bool|array $about): ?string => self::isDescription($about)
                ? null : 'The text about teaching is Markdown of at most '.ProgramFields::DESCRIPTION_MAX.' characters, each line ended by a line feed, with no control character but a tab, or empty.',
            self::ORGANIZATION_ABOUT_MEMBERSHIP => static fn (string|int|bool|array $about): ?string => self::isDescription($about)
                ? null : 'The text about membership is Markdown of at most '.ProgramFields::DESCRIPTION_MAX.' characters, each line ended by a line feed, with no control character but a tab, or empty.',
            self::SECURITY_CONTACT => static fn (string|int|bool|array $contact): ?string => is_string($contact) && mb_strlen($contact) <= self::CONTACT_MAX_LENGTH && ($contact === '' || self::contactAddress($contact) !== null)
                ? null : 'A security contact is an email address or an https address, or nothing; at most '.self::CONTACT_MAX_LENGTH.' characters.',
            self::STORED_LOG_LEVEL => static fn (string|int|bool|array $level): ?string => is_string($level) && LogLevel::tryFrom($level) !== null
                ? null : 'The level is debug, info, warning or error.',
            self::STORED_LOG_KEEP_DAYS => static fn (string|int|bool|array $days): ?string => is_int($days) && $days >= 1
                ? null : 'Lines are kept for at least one day.',
            self::HEALTH_SCHEDULER_QUIET_SECONDS => self::atLeastATick(...),
            self::HEALTH_WORKER_WAIT_SECONDS => self::atLeastATick(...),
            self::ALERT_TRANSPORT => static fn (string|int|bool|array $id): ?string => is_string($id) && ($id === '' || PublicId::fromText($id) instanceof PublicId)
                ? null : 'This is a message transport\'s id, or empty for no alert.',
            self::ALERT_DESTINATION => static fn (string|int|bool|array $place): ?string => is_string($place) && mb_strlen($place) <= self::NAME_MAX_LENGTH && preg_match('/[\r\n]/', $place) !== 1
                ? null : 'A place is one line of up to '.self::NAME_MAX_LENGTH.' characters, or empty for no alert.',
            self::ALERT_REPEAT_SECONDS => static fn (string|int|bool|array $seconds): ?string => is_int($seconds) && $seconds >= self::LEAST_ALERT_REPEAT_SECONDS && $seconds <= self::MOST_ALERT_REPEAT_SECONDS
                ? null : 'This setting is a whole number of seconds from '.self::LEAST_ALERT_REPEAT_SECONDS.' to '.self::MOST_ALERT_REPEAT_SECONDS.'.',
        ];
    }

    /**
     * What is wrong with a health setting's value: it is a whole number of seconds, a minute or more.
     *
     * @param  string|int|bool|array<array-key, mixed>  $seconds  The value.
     */
    private static function atLeastATick(string|int|bool|array $seconds): ?string
    {
        return is_int($seconds) && $seconds >= self::LEAST_HEALTH_SECONDS
            ? null : 'This is a whole number of seconds, at least '.self::LEAST_HEALTH_SECONDS.'.';
    }

    /**
     * Whether a value is text of one line, with no break of any type, and no more than it may be. Text
     * that is not UTF-8 is not a line.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  int  $most  The most characters it may hold.
     */
    private static function isOneLine(string|int|bool|array $value, int $most): bool
    {
        return is_string($value) && mb_strlen($value) <= $most && preg_match('/[\r\n\v\f\x{85}\x{2028}\x{2029}]/u', $value) === 0;
    }

    /**
     * Whether a value is plain text of any number of lines, each ended by a line feed alone, with no other
     * control character, and no more than it may be; or empty. Text that is not UTF-8 is not plain text.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  int  $most  The most characters it may hold.
     */
    private static function isPlainLines(string|int|bool|array $value, int $most): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $most
            && preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{85}\x{2028}\x{2029}]/u', $value) === 0;
    }

    /**
     * Whether a value is text as a program's description is kept: at most a description's length, holding
     * only what a description takes ({@see PlainDocumentText::body()}), with every line ended by a line feed
     * alone, since a setting is kept as it is sent; or empty. Text that is not UTF-8 is not a description.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    private static function isDescription(string|int|bool|array $value): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= ProgramFields::DESCRIPTION_MAX
            && PlainDocumentText::body()->takes($value) && ! str_contains($value, "\r");
    }

    /**
     * Whether a value is a postal address: text of a few lines, each ended by a line feed alone, with no
     * other control character and no blank line, and no more than it may be; or empty.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    private static function isPostalAddress(string|int|bool|array $value): bool
    {
        if (! is_string($value) || mb_strlen($value) > self::POSTAL_ADDRESS_MAX_LENGTH) {
            return false;
        }
        if ($value === '') {
            return true;
        }
        $lines = explode("\n", $value);

        return count($lines) <= self::POSTAL_ADDRESS_MOST_LINES
            && preg_match('/[\x00-\x09\x0B-\x1F\x7F\x{85}\x{2028}\x{2029}]/u', $value) === 0
            && array_filter($lines, static fn (string $line): bool => trim($line) === '') === [];
    }

    /**
     * The security contact as the address it is published at (SEC-31, RFC 9116): `mailto:` and the
     * email address, or the https address as it is.
     *
     * @param  string  $contact  The setting's value.
     * @return ?string Null when the value is neither, the empty value of no contact included.
     */
    public static function contactAddress(string $contact): ?string
    {
        if (filter_var($contact, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:'.$contact;
        }
        if (filter_var($contact, FILTER_VALIDATE_URL) !== false && strtolower((string) parse_url($contact, PHP_URL_SCHEME)) === 'https' && preg_match('/\s/', $contact) !== 1) {
            return $contact;
        }

        return null;
    }
}
