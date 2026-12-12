<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\People\SignInAddressRepository;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\SignInAddressService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignInPages\Passwords;

/**
 * The census of every place in the server's code that changes how a person signs in or makes a credential
 * (docs/design.md API-18, API-22, PRM-14): each call of a method that changes a person's own sign-in
 * address, gives or moves a sign-in address, sets a password, sets up a second factor or replaces its
 * recovery codes, or makes a personal token or an integration key, with the operation it runs in and the
 * reason it is safe there. Beginning a second factor's set-up (`newAuthenticator`, `beginPasskey`) stores
 * nothing and is not held; the set-up is held where it is confirmed. The commands that make a signing key
 * make no person's credential and are not held. The route walk holds an operation by what it
 * declares; this holds the code by what it calls, so a call added anywhere, in an operation that declares
 * no such change, fails until it is reviewed and given its row.
 *
 * A call is found where a file names one of these methods on a parameter or a property typed with its class
 * (`$this->signInAddresses->changeOwnAddress(`, `$keys->make(`), on the class resolved from the container in the same
 * expression, or on `$this` inside the class itself. Each row names the method, the file under server/, how
 * many times the file calls it, the operation (an operation id, a sign-in page by its method and path, or a
 * command by its name) and the reason.
 *
 * It holds the innermost call, the one into these classes. Where a row names a service of its own (the
 * sign-in pages' flows, the address requests and undos), a new operation that calls that service is not
 * held here: the route walk holds it by what it declares.
 */
final class CredentialCallCensus
{
    /**
     * The methods that change how a person signs in or make a credential, by the class that declares them.
     *
     * @var array<class-string, list<string>>
     */
    public const array METHODS = [
        SignInAddressRepository::class => ['changeOwnAddress', 'setFirstAddress', 'setUnconfirmedAddress', 'undoOwnChange', 'changeAddressForAnother', 'releaseAddressForMerge'],
        SignInAddressService::class => ['changeOwnAddress', 'setFirstAddress', 'setUnconfirmedAddress', 'undoOwnChange', 'changeAddressForAnother', 'releaseAddressForMerge'],
        Passwords::class => ['set'],
        SecondFactorService::class => ['setUpAuthenticator', 'registerPasskey', 'newRecoveryCodes', 'ownRecoveryCodes'],
        PersonalTokenService::class => ['make'],
        IntegrationKeyService::class => ['make', 'makeTied', 'makeKnown', 'replace'],
    ];

    /** @var list<string> The folders of the server's code the census reads, under server/. The fixtures and samples under `database/` make credentials for the tests and the development site, and no operation reaches them. */
    public const array FOLDERS = ['app'];

    /** @var list<array{string, string, int, string, string}> Each place: the method, the file under server/, the calls, the operation, the reason. */
    public const array ROWS = [
        ['IntegrationKeyService::make', 'app/Console/Commands/Client/AddCommand.php', 1, 'mh client add', 'A command run on the server by whoever runs it; it is no operation of the API, and no token or key reaches it.'],
        ['IntegrationKeyService::make', 'app/Console/Commands/Client/AddKeyCommand.php', 1, 'mh client add-key', 'A command run on the server by whoever runs it; it is no operation of the API, and no token or key reaches it.'],
        ['IntegrationKeyService::make', 'app/Http/Controllers/Api/IntegrationKeys/MakeIntegrationKey.php', 1, 'makeIntegrationKey', 'The operation declares ChangesCredentials, so no personal token or key reaches it.'],
        ['IntegrationKeyService::makeTied', 'app/Http/Controllers/Api/IntegrationKeys/MakeIntegrationKey.php', 1, 'makeIntegrationKey', 'The operation declares ChangesCredentials, so no personal token or key reaches it.'],
        ['IntegrationKeyService::replace', 'app/Http/Controllers/Api/IntegrationKeys/ReplaceIntegrationKey.php', 1, 'replaceIntegrationKey', 'The operation declares ChangesCredentials, so no personal token or key reaches it.'],
        ['Passwords::set', 'app/Services/SignInPages/PasswordChanges.php', 1, 'changeOwnPassword; setPasswordFromLink; POST signIn/security/password; POST signIn/newPassword', 'changeOwnPassword declares ChangesCredentials, and the sign-in pages are reached by a browser\'s own session alone, never by a token or a key; setPasswordFromLink is reached by the frontend\'s key with the secret of a link sent to the person\'s own address, which proves they hold it, and it acts for that person alone.'],
        ['PersonalTokenService::make', 'app/Http/Controllers/Api/SignIn/MakePersonalToken.php', 1, 'makePersonalToken', 'The operation declares ChangesCredentials, so no personal token or key reaches it.'],
        ['SecondFactorService::ownRecoveryCodes', 'app/Http/Controllers/Api/FrontendAuthenticators/MakeRecoveryCodes.php', 1, 'makeRecoveryCodes', 'The operation declares ChangesCredentials, so no personal token or key reaches it.'],
        ['SecondFactorService::ownRecoveryCodes', 'app/Http/Controllers/SignIn/SecondFactor/FactorsPage.php', 1, 'POST signIn/security/secondFactor/recoveryCodes', 'A sign-in page, reached by a browser\'s own session alone, never by a token or a key.'],
        ['SecondFactorService::newRecoveryCodes', 'app/Services/SignInPages/SignInAddressUndos.php', 1, 'POST signIn/undoAddress', 'A sign-in page, reached by the link sent to the address that was replaced, never by a token or a key.'],
        ['SecondFactorService::registerPasskey', 'app/Services/SecondFactorPages/PasskeySetUpFlows.php', 1, 'registerPasskey; POST signIn/security/secondFactor/passkey/register', 'The operation declares ChangesCredentials, and the sign-in pages are reached by a browser\'s own session alone, never by a token or a key.'],
        ['SecondFactorService::setUpAuthenticator', 'app/Services/SecondFactorPages/AuthenticatorSetUpFlows.php', 1, 'confirmAuthenticatorSetUp; POST signIn/security/secondFactor/authenticator/confirm', 'The operation declares ChangesCredentials, and the sign-in pages are reached by a browser\'s own session alone, never by a token or a key.'],
        ['SignInAddressRepository::setFirstAddress', 'app/Services/Imports/PeopleImport.php', 1, 'startImportRun; refreshPersonFromImport; the import\'s jobs', 'It gives a first address only to a person who has none and never moves one, and an address another person signs in with stays for messages alone; nobody\'s sign-in that is there changes.'],
        ['SignInAddressRepository::setFirstAddress', 'app/Services/Items/ItemPurchaseType.php', 1, 'completePurchase', 'It gives a first address only to the new person a visitor\'s recurring donation puts on record, who has none; an address another person signs in with stays for messages alone.'],
        ['SignInAddressRepository::setFirstAddress', 'app/Services/Joining/MembershipPurchaseType.php', 1, 'completePurchase', 'It gives a first address only to the new person a visitor\'s purchase puts on record, who has none; an address another person signs in with stays for messages alone.'],
        ['SignInAddressRepository::setFirstAddress', 'app/Services/Memberships/MembershipInvitations.php', 1, 'acceptMembershipInvitation', 'It gives a first address only to the new person the invitation makes, and the link sent to that address proved it.'],
        ['SignInAddressRepository::setFirstAddress', 'app/Services/Memberships/PlanPeople.php', 1, 'addMembershipPerson', 'It gives a first address only to the new child a payer adds, who has none.'],
        ['SignInAddressRepository::setUnconfirmedAddress', 'app/Services/Memberships/PlanPeople.php', 1, 'sendMembershipPersonSetUpLink', 'It gives an address only to a person on the plan who has never signed in and has no confirmed address; the caller\'s own address is refused, and one another record signs in with is not given.'],
        ['SignInAddressRepository::releaseAddressForMerge', 'app/Services/People/PersonMergeService.php', 1, 'mergePeopleWithSignIn', 'An admin keeps one of two other people\'s sign-ins after a recent reauthentication; a merge of the caller\'s own record is refused, and mergePeople refuses two records that both sign in.'],
        ['SignInAddressRepository::changeOwnAddress', 'app/Services/Registrations/RegistrationAddressConfirmations.php', 1, 'confirmRegistrationAddress', 'Only the token of the link sent to a buyer\'s address reaches it, and it gives that address to a buyer on file nowhere else; a signed-in buyer\'s purchase keeps no address to give.'],
        ['SignInAddressRepository::changeOwnAddress', 'app/Services/SignInPages/AdminAdditions.php', 1, 'mh admin add', 'A command run on the server by whoever runs it; it is no operation of the API, and no token or key reaches it.'],
        ['SignInAddressRepository::changeOwnAddress', 'app/Services/SignInPages/SignInAddressRequests.php', 1, 'POST signIn/confirmAddress', 'A sign-in page, reached by the link sent to the new address the person asked for, which proves they hold it; never by a token or a key.'],
        ['SignInAddressRepository::changeAddressForAnother', 'app/Services/SignInPages/SignInAddressRequests.php', 1, 'POST signIn/confirmAddress', 'A sign-in page, reached by the link sent to the new address an admin gave the person, which proves the address is held; never by a token or a key.'],
        ['SignInAddressRepository::undoOwnChange', 'app/Services/SignInPages/SignInAddressUndos.php', 1, 'POST signIn/undoAddress', 'A sign-in page, reached by the link sent to the address that was replaced, never by a token or a key.'],
    ];

    /**
     * What is wrong with the census, read against the code of the folders given: a call with no row, or
     * more or fewer calls in a file than its row says; a row whose call is not there; and a row with no
     * operation or no reason.
     *
     * @param  list<string>  $folders  The folders of code to read, under server/.
     * @param  list<array{string, string, int, string, string}>  $rows  The census.
     * @return list<string>
     */
    public static function findings(array $folders, array $rows = self::ROWS): array
    {
        $found = [];
        foreach ($folders as $folder) {
            foreach (self::files(base_path($folder)) as $path) {
                foreach (self::callsIn($path) as $call => $count) {
                    $found[$call.' '.self::relative($path)] = $count;
                }
            }
        }
        $findings = [];
        $listed = [];
        foreach ($rows as [$call, $file, $calls, $operation, $reason]) {
            $key = $call.' '.$file;
            $listed[$key] = true;
            if (! isset($found[$key])) {
                $findings[] = "the census row of {$call} in {$file} names no call there, so it goes";
            } elseif ($found[$key] !== $calls) {
                $findings[] = "{$file}: calls {$call} {$found[$key]} times, where its census row says {$calls}: each call is reviewed";
            }
            if (trim($operation) === '' || trim($reason) === '') {
                $findings[] = "the census row of {$call} in {$file} names no operation or gives no reason";
            }
        }
        foreach ($found as $key => $count) {
            if (! isset($listed[$key])) {
                [$call, $file] = explode(' ', $key, 2);
                $findings[] = "{$file}: calls {$call}, which changes how a person signs in or makes a credential, and has no census row with its operation and reason";
            }
        }
        sort($findings);

        return $findings;
    }

    /**
     * Each method of the census a file calls, as `Class::method`, with how many times.
     *
     * @param  string  $path  The file.
     * @return array<string, int>
     */
    private static function callsIn(string $path): array
    {
        $source = (string) file_get_contents($path);
        $class = self::classOf($source, $path);
        $named = $class === null ? [] : self::namesTypedIn(new \ReflectionClass($class));
        $calls = [];
        foreach (self::METHODS as $target => $methods) {
            $label = self::label($target);
            $receivers = array_map(static fn (string $name): string => '\$(?:this->)?'.preg_quote($name, '/'), $named[$target] ?? []);
            $receivers[] = '(?:app|make|resolve)\(\s*\\\\?(?:[A-Za-z_\\\\]+\\\\)?'.preg_quote(class_basename($target), '/').'::class\s*\)';
            if ($class === $target) {
                $receivers[] = '\$this';
            }
            foreach ($methods as $method) {
                $count = preg_match_all('/(?:'.implode('|', $receivers).')\s*->\s*'.preg_quote($method, '/').'\s*\(/', $source);
                if ($count > 0) {
                    $calls[$label.'::'.$method] = ($calls[$label.'::'.$method] ?? 0) + $count;
                }
            }
        }

        return $calls;
    }

    /**
     * The names a class gives, by the class of the census they are typed with: its properties, and the
     * parameters of each of its methods (a promoted parameter is a property too).
     *
     * @param  \ReflectionClass<object>  $class  The class.
     * @return array<class-string, list<string>>
     */
    private static function namesTypedIn(\ReflectionClass $class): array
    {
        $typed = [];
        $note = static function (?\ReflectionType $type, string $name) use (&$typed): void {
            foreach ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$type] as $one) {
                if ($one instanceof \ReflectionNamedType && isset(self::METHODS[$one->getName()])) {
                    $typed[$one->getName()][] = $name;
                }
            }
        };
        foreach ($class->getProperties() as $property) {
            $note($property->getType(), $property->getName());
        }
        foreach ($class->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                $note($parameter->getType(), $parameter->getName());
            }
        }

        return array_map(static fn (array $names): array => array_values(array_unique($names)), $typed);
    }

    /**
     * The class, interface, enum or trait a file declares, by its namespace and its name; null for a file
     * that declares none that can be loaded.
     *
     * @param  string  $source  The file's text.
     * @param  string  $path  The file.
     * @return ?class-string
     */
    private static function classOf(string $source, string $path): ?string
    {
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $match) !== 1) {
            return null;
        }
        $name = $match[1].'\\'.pathinfo($path, PATHINFO_FILENAME);

        return class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name) ? $name : null;
    }

    /**
     * The name a method of the census is listed under: an interface and the one class that implements it
     * are listed as the interface.
     *
     * @param  class-string  $target  The class that declares the method.
     */
    private static function label(string $target): string
    {
        return class_basename($target === SignInAddressService::class ? SignInAddressRepository::class : $target);
    }

    /**
     * Every PHP file under a folder, in a fixed order.
     *
     * @param  string  $folder  The folder.
     * @return list<string>
     */
    private static function files(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * A file's path under server/.
     *
     * @param  string  $path  The file.
     */
    private static function relative(string $path): string
    {
        return ltrim(substr($path, strlen(base_path())), '/');
    }
}
