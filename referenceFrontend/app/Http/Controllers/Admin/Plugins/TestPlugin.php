<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\PluginTestResult;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Runs a plugin's own test against its outside system with the settings as saved (docs/design.md
 * ADM-4, INT-11), by `testPlugin`, with the idempotency key the page drew, so a test sent twice is run
 * once. A refusal names the form and keeps the key that was sent, so after an answer whose outcome is
 * not known the page draws that key again and the next press repeats this sending ({@see IdempotencyKeys}).
 * A test that did not pass is not a refusal: the page says so in the API's words, as a warning. It leads
 * back to the plugin's page, keeping where the page was opened from.
 */
final readonly class TestPlugin
{
    /** The code the page's warning carries for a test that did not pass; it is the frontend's, not the API's. */
    public const string NOT_PASSED = 'testNotPassed';

    /** The form's name on its page. */
    public const string FORM = 'selfTest';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  A refusal sent back to the page.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private FormOutcome $outcome,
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
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...OpenedFrom::keptOrSent($request)]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);
        $answer = $this->api->testPlugin($pluginId, $key);
        if (! $answer instanceof PluginTestResult) {
            return $this->answers->settle($answer, 'testPlugin', $page, '', null, $key === null ? [] : [IdempotencyKeys::FIELD => $key], self::FORM);
        }

        return $answer->passed
            ? $this->outcome->done($request, $page, 'The test passed. '.$answer->detail)
            : $this->outcome->refusedShown($request, new ShownRefusal(self::NOT_PASSED, 'The test did not pass. '.$answer->detail), null, $page, []);
    }
}
