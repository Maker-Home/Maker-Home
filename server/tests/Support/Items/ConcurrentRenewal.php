<?php

declare(strict_types=1);

namespace Tests\Support\Items;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Integrations\PluginFolders;
use App\Services\Items\Items;
use App\Services\Items\RecurringItems;
use App\Services\Items\RenewalCharges;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Items\ItemTake;
use App\Support\Items\RecurringItemView;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that renews a holding, runs the billing schedule for its payer, or takes another
 * item for its payer, at the same
 * moment as others, for the tests of things sent together: each boots the application afresh against the
 * run's database and reads the test's own plugin folders. Started as `php -r` with the run's environment;
 * once booted it says `ready` on a line of its own and waits at the gate, a session lock the test holds,
 * then does its act and prints `renewed`, `billed` or `taken`, or the refusal's code. A renewal, and a take
 * given one, carry the amount their caller was shown. An exception is left to end
 * the process with its message, which the test reads as a failure.
 */
final class ConcurrentRenewal
{
    /** The act that renews the holding, as its holder. */
    public const string RENEW = 'renew';

    /**
     * The act that renews the holding as the person who paid for it when the process started, signed in, who
     * may charge their own saved method alone, asked under the renewal's locks by the operation's own check.
     */
    public const string RENEW_AS_PAYER = 'renewAsPayer';

    /** The act that runs the billing schedule for the holding's payer today. */
    public const string BILL = 'bill';

    /** The act that takes another item for the holding's payer, who holds and pays for it. */
    public const string TAKE = 'take';

    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $act  {@see RENEW}, {@see RENEW_AS_PAYER}, {@see BILL} or {@see TAKE}.
     * @param  string  $holdingId  The holding's public id.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $termId  For {@see TAKE}, the public id of the item's term; empty otherwise.
     * @param  string  $shown  The amount shown, in minor units of the currency, for {@see RENEW}, and for
     *                         {@see TAKE} where its take carries one; empty for a take sent what its preview gives.
     */
    public static function command(string $act, string $holdingId, string $currency, string $folders, string $gate, string $termId = '', string $shown = ''): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$act, $holdingId, $currency, $folders, $gate, $termId, $shown])).');';
    }

    /**
     * Boot the application, wait at the gate and do the act.
     *
     * @param  string  $act  {@see RENEW}, {@see RENEW_AS_PAYER}, {@see BILL} or {@see TAKE}.
     * @param  string  $holdingId  The holding's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     * @param  string  $termId  For {@see TAKE}, the public id of the item's term; empty otherwise.
     * @param  string  $shown  The amount shown, in minor units; empty for a take sent what its preview gives.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $act, string $holdingId, string $currency, string $folders, string $gate, string $termId = '', string $shown = ''): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext($act === self::BILL ? FakeActorContext::job('queuedJob:billing') : FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $holding = (new RecurringItem)->newQuery()->where('public_id', $holdingId)->first() ?? throw new \RuntimeException('No such holding.');
        $holder = (new Person)->newQuery()->whereKey($holding->holder_person_id)->first() ?? throw new \RuntimeException('No such person.');
        $payer = (new Person)->newQuery()->whereKey($holding->payer_person_id)->first() ?? throw new \RuntimeException('No such person.');
        // A take is sent what its preview gives before the gate opens, or the amount the test chose.
        $term = $act === self::TAKE ? ($app->make(Items::class)->findTerm($termId)[0] ?? throw new \RuntimeException('No such term.')) : null;
        $expected = $term === null || $shown !== '' ? new Money((int) $shown, $currency) : RecurringItemFixture::shown($app->make(RecurringItems::class), $payer, $term);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        if ($term !== null) {
            $taken = $app->make(RecurringItems::class)->take(new ItemTake($payer, $term, $payer, $expected));
            fwrite(STDOUT, $taken instanceof Refusal ? $taken->code->value : 'taken');

            return;
        }
        if ($act === self::BILL) {
            $run = $app->make(BillingSchedule::class)->run($payer, $app->make(MembershipDays::class)->today());
            fwrite(STDOUT, $run instanceof Refusal ? $run->code->value : 'billed');

            return;
        }
        if ($act === self::RENEW_AS_PAYER) {
            $caller = new Caller(CredentialType::Token, $payer->publicId(), $payer->publicId(), [TokenScope::Everything]);
            $charges = $app->make(RenewalCharges::class);
            $answer = $app->make(RecurringItems::class)->renew($holding, ActedBy::person($payer), null, static fn (RecurringItemView $locked): ?Refusal => $charges->refusal($caller, $locked), new Money((int) $shown, $currency));
            fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'renewed');

            return;
        }
        $answer = $app->make(RecurringItems::class)->renew($holding, ActedBy::person($holder), null, static fn (RecurringItemView $locked): ?Refusal => null, new Money((int) $shown, $currency));
        fwrite(STDOUT, $answer instanceof Refusal ? $answer->code->value : 'renewed');
    }
}
