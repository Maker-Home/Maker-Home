<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\PluginAction;
use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginActionDone;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFacts;
use App\Contracts\Capabilities\PluginField;
use App\Contracts\Capabilities\PluginForm;
use App\Contracts\Capabilities\PluginPage;
use App\Contracts\Capabilities\PluginRecordReference;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\PluginTone;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * A plugin that describes its page (INT-6), whose sections and answers a test scripts ({@see PluginScript}):
 * a message transport that sends nothing. Unless the script gives its sections, it describes one of every
 * type: a text, facts, actions (one done at once, one off with a reason, one behind an "are you sure" that
 * asks the permission to view imports, one that opens its form and one that opens its table), a form of a
 * field of every type, and a table of a column of every type, of two rows, the first naming a person of
 * no record. A press is kept
 * in the script and answered with a sentence that names it; the action `refused` is refused in its words,
 * and told to answer nonsense it names its signing secret. A plugin of this class in a test's manifest
 * declares `describesPage`.
 */
final readonly class FakePagePlugin implements MessageTransportInterface, PluginPage
{
    /** The words the action `refused` is refused with. */
    public const string REFUSED = 'The company is closed for the night.';

    /**
     * @param  PluginContext  $context  Its name, settings and store.
     * @param  PluginScript  $script  What the test says it does.
     */
    public function __construct(
        private PluginContext $context,
        private PluginScript $script,
    ) {}

    /**
     * The manifest of a plugin of this class: the scripted plugin's, describing its page, with no webhook.
     *
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        return ['class' => self::class, 'abilities' => ['carriesEmail', 'describesPage'], 'webhook' => null];
    }

    /**
     * Pass.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'It sends nothing.');
    }

    /**
     * Take a message and send nothing.
     *
     * @param  OutgoingMessage  $message  The message.
     */
    #[\Override]
    public function send(OutgoingMessage $message): SentMessage
    {
        return new SentMessage('page-'.$message->idempotencyKey, new \DateTimeImmutable);
    }

    /**
     * None.
     *
     * @param  string  $email  The address.
     */
    #[\Override]
    public function findAccountByEmail(string $email): ?string
    {
        return null;
    }

    /**
     * What the script gives, or one section of every type; told to answer nonsense, a text that names its signing secret.
     *
     * @return list<object>
     */
    #[\Override]
    public function sections(): array
    {
        if ($this->script->before($this->context->name, 'sections')) {
            return [new PluginText('leak', 'The secret is '.($this->context->settings->text('signingSecret') ?? 'not set').'.')];
        }
        $given = $this->script->pageSections[$this->context->name] ?? null;

        return $given !== null ? $given() : $this->every();
    }

    /**
     * Keep the press and say what was done; refuse the action `refused`; told to answer nonsense, name the signing secret.
     *
     * @param  PluginActionCall  $call  The press.
     */
    #[\Override]
    public function invoke(PluginActionCall $call): PluginActionDone|Refusal
    {
        $nonsense = $this->script->before($this->context->name, 'invoke');
        $this->script->pressed[$this->context->name][] = $call;
        if ($nonsense) {
            return new PluginActionDone('Done with '.($this->context->settings->text('signingSecret') ?? 'nothing').'.');
        }
        if ($call->action === 'refused') {
            return new Refusal(RefusalCode::NotFound, self::REFUSED, 'The fake plugin refuses this action with a code of its own.');
        }

        return new PluginActionDone("Did {$call->action}.");
    }

    /**
     * One section of every type.
     *
     * @return list<PluginText|PluginTable|PluginForm|PluginActions|PluginFacts>
     */
    private function every(): array
    {
        $rows = [
            new PluginRow(['who' => PluginCell::reference(new PluginRecordReference(PluginReferenceType::Person, 'NoSuchOne1')), 'state' => PluginCell::status('Paid', PluginTone::Good)]),
            new PluginRow(['note' => PluginCell::text('First'), 'count' => PluginCell::number(2), 'amount' => PluginCell::money(new Money(4500, 'USD')), 'at' => PluginCell::moment(new \DateTimeImmutable('2030-05-04T18:30:00Z')), 'paid' => PluginCell::boolean(true)]),
        ];

        return [
            new PluginText('about', "Payouts are read **each night**.\n\n<script>alert(1)</script>", 'About'),
            new PluginFacts('account', [new PluginFact('Account', 'Sample account')], 'Account'),
            new PluginActions('tools', [
                new PluginAction('syncNow', 'Sync now'),
                new PluginAction('archive', 'Archive', enabled: false, disabledReason: 'Nothing to archive yet.'),
                new PluginAction('refused', 'Try it', confirm: 'Try it now?', permission: Permission::SystemImportRunView),
                new PluginAction('openForm', 'Send invoice', opens: 'invoice'),
                new PluginAction('openTable', 'Show payouts', opens: 'payouts', permission: Permission::SystemPluginSettingView),
            ], 'Tools'),
            new PluginForm('invoice', [
                new PluginField('note', PluginSettingType::Text, 'Note', needed: true),
                new PluginField('copies', PluginSettingType::Integer, 'Copies'),
                new PluginField('share', PluginSettingType::Number, 'Share'),
                new PluginField('urgent', PluginSettingType::Boolean, 'Urgent'),
                new PluginField('link', PluginSettingType::Url, 'Link'),
                new PluginField('account', PluginSettingType::Choice, 'Account', choices: [new SettingChoice('acct-1', 'Checking'), new SettingChoice('acct-2', 'Savings')]),
                new PluginField('pin', PluginSettingType::Text, 'PIN', secret: true),
            ], new PluginAction('sendInvoice', 'Send invoice'), 'Send an invoice'),
            new PluginTable('payouts', [
                new PluginColumn('who', 'Who', PluginCellType::Reference),
                new PluginColumn('state', 'State', PluginCellType::Status),
                new PluginColumn('note', 'Note', PluginCellType::Text),
                new PluginColumn('count', 'Count', PluginCellType::Number),
                new PluginColumn('amount', 'Amount', PluginCellType::Money),
                new PluginColumn('at', 'When', PluginCellType::Moment),
                new PluginColumn('paid', 'Paid', PluginCellType::Boolean),
            ], $rows, title: 'Payouts'),
        ];
    }
}
