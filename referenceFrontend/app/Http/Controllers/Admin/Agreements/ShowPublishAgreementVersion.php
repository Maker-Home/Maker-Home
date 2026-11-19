<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Agreements;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/agreements/{agreementKey}/versions/new`: the form that publishes a new version of an
 * agreement (docs/design.md AGR-1, AGR-3, W-18): its text, which starts as the text people sign now, to
 * be changed; whether everyone must sign again, unticked to start, and by which day, tomorrow or later
 * in the organization's time zone; and whether signatures expire with time, which starts as the
 * agreement says now, and so with "no" chosen for one whose signatures never expire. It carries the
 * idempotency key its press sends. The list opens it in a modal, and it is a page of its own with script
 * off.
 */
final readonly class ShowPublishAgreementVersion
{
    /**
     * @param  Agreements  $agreements  The agreement, from the list.
     * @param  ApiClient  $api  The version people sign now.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  ClockInterface  $clock  Now, for the first day the day to sign again by may be.
     * @param  OrganizationTime  $time  The organization's time zone, whose days those are.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private Agreements $agreements,
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
        private ClockInterface $clock,
        private OrganizationTime $time,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $agreementKey  The agreement, from the path.
     *
     * @throws NotFoundHttpException For a key no agreement has.
     */
    public function __invoke(Request $request, string $agreementKey): Response
    {
        $agreement = $this->agreements->find($agreementKey);
        if ($agreement instanceof Refusal) {
            return $this->pages->refusedPage($agreement, 'listAgreements', 'Publish a new version');
        }
        if ($agreement === null) {
            throw new NotFoundHttpException;
        }
        $current = $this->api->readAgreementVersion($agreementKey, (string) $agreement->currentVersion->number);
        if ($current instanceof Refusal) {
            return $this->pages->refusedPage($current, 'readAgreementVersion', 'Publish a new version');
        }

        return new Response($this->views->make('admin.agreements.publish', [
            'agreement' => $agreement,
            'currentText' => $current->text,
            'idempotencyKey' => $this->keys->forForm($request, PublishAgreementVersion::FORM),
            'tomorrow' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->time->zone())->modify('+1 day')->format('Y-m-d'),
        ])->render());
    }
}
