<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PluginTestResult;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Runs a plugin's own test against its outside system with the settings as saved (docs/design.md
 * ADM-4, INT-11), by `testPlugin`, with the idempotency key the page drew, so a test sent twice is run
 * once. A test that did not pass is not a refusal: the page says so in the API's words, as a warning.
 */
final readonly class TestPlugin
{
    /** The code the page's warning carries for a test that did not pass; it is the frontend's, not the API's. */
    public const string NOT_PASSED = 'testNotPassed';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refusal sent back to the page.
     * @param  AdminFeedback  $feedback  What the page says.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Run the test.
     *
     * @param  Request  $request  The form, with `idempotencyKey`.
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(Request $request, string $pluginId): RedirectResponse
    {
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]);
        $answer = $this->api->testPlugin($pluginId, FormInput::filled($request, 'idempotencyKey'));
        if (! $answer instanceof PluginTestResult) {
            return $this->answers->settle($answer, 'testPlugin', $page, '');
        }
        if ($answer->passed) {
            $this->feedback->done('The test passed. '.$answer->detail);
        } else {
            $this->feedback->refused(new ShownRefusal(self::NOT_PASSED, 'The test did not pass. '.$answer->detail));
        }

        return new RedirectResponse($page, 303);
    }
}
