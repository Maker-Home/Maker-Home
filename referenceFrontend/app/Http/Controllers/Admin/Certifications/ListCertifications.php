<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications`: the Certifications page (docs/design.md CERT-1, ADM-1): a page of the API's
 * list (listCertifications), by name, deleted ones among them, which keeps to the certifications the
 * caller's limits reach. Each row names the certification, which opens its page, the area it is managed
 * from, how long a period lasts, whether it may be granted by hand and its status. Over the list stands
 * the list's bar ({@see ListBars}), drawn from what the list declares ({@see CertificationList}): its
 * address is read by the list's reader, which keeps what the operation allows, and an address it had to
 * mend is answered with a redirect to the address as mended. Its Views holds the saved views of the report
 * `certificationList`, and the open one is kept from the address while the bar names it. New certification is drawn where the person may manage
 * certifications. One call.
 */
final readonly class ListCertifications
{
    /** The page's title. */
    public const string TITLE = 'Certifications';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  CertificationList  $certifications  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private CertificationList $certifications,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(CertificationList::ROUTE, CertificationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $certifications = $this->certifications->page($query);
        if ($certifications instanceof Refusal) {
            return $this->pages->refusedPage($certifications, 'listCertifications', self::TITLE);
        }

        return new Response($this->views->make('admin.certifications.index', [
            'certifications' => $certifications,
            'bar' => $bar,
            'filtered' => $query->withoutPage() !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }
}
