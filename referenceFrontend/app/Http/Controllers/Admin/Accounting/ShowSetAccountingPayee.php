<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Accounting;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/accounting-payees/new?type=vendor|customer&from=…`: Set vendor, or Set
 * customer, the form that names the person's vendor, or customer, in the books (docs/design.md QBO-4, W-150),
 * opened in a modal from a posting of theirs that waits on the page Accounting postings
 * ({@see ListAccountingPostings}), a page of its own with script off ({@see SetAccountingPayee}). It keeps the
 * address of the list it was opened from ({@see OpenedFrom}), which Cancel and its save go back to. It
 * picks from the accounting plugin's list `vendors`, or `customers`, and is titled by the plugin's name and the
 * person's. It reads who is calling, the accounting plugin and the person, together. Where no accounting
 * plugin is on, it says so and offers nothing; the picker is drawn disabled for a person who may not read the
 * plugin's lists, which hold its company's customers and vendors.
 */
final readonly class ShowSetAccountingPayee
{
    /** The plugin's list for each type. */
    public const array LISTS = ['vendor' => 'vendors', 'customer' => 'customers'];

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AccountingPlugin  $books  The accounting plugin whose list it picks from.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The form's key.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The list it goes back to.
     */
    public function __construct(
        private CurrentPerson $access,
        private AccountingPlugin $books,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the type in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $type = FormInput::query($request, 'type') === 'customer' ? 'customer' : 'vendor';
        $this->books->ask();
        $asked = $this->pool->readPerson($personId);
        $plugin = $this->books->plugin();
        $person = $asked->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Set '.$type);
        }
        if ($plugin === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal(RefusalCode::NotFound->value, 'No accounting plugin is on.'), 'Set '.$type);
        }

        return new Response($this->views->make('admin.money.accounting.setPayee', [
            'title' => 'Set the '.$plugin->name.' '.$type.' of '.$person->displayName,
            'type' => $type,
            'list' => self::LISTS[$type],
            'pluginId' => $plugin->id,
            'pluginName' => $plugin->name,
            'personId' => $personId,
            'personName' => $person->displayName,
            'back' => OpenedFrom::afterGone($request, $this->urls->route('admin.accountingPostings.index')),
            'kept' => OpenedFrom::kept($request),
            'idempotencyKey' => $this->keys->forForm($request, SetAccountingPayee::FORM),
        ])->render());
    }
}
