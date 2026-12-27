<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiClient;
use App\ApiClient\InvokePluginActionRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PluginActionResult;
use App\ApiClient\PluginFormField;
use App\ApiClient\PluginSection;
use App\ApiClient\PluginSettingType;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plugins/{pluginId}/sections/{sectionKey}/invoke`: a press of an action a plugin offers on its page, one call, with
 * the idempotency key the page drew, so a press sent twice is done once (INT-6, API-4, SEC-59).
 *
 * A form's action sends its fields, each as the type the form declares, read from the form's section as the
 * plugin gives it now: a whole number, a number, a yes or no, a choice by its id, or the text typed where it
 * does not read as its type, which the API then refuses in its own words; an emptied field goes as null. A
 * secret is never kept as old input. What the plugin did, in its own sentence, stands at the head of its
 * sections, which are drawn again with the page's head; a refusal names the action's form, so it is drawn under the fields at fault, or beside the control
 * pressed. A form sent from its own page goes back to it on a refusal, so a refusal in the dialog is drawn
 * in the dialog.
 */
final readonly class InvokePluginAction
{
    /** The beginning of the name of an action's form on its page. */
    public const string FORM = 'pluginAction';

    /** The field that marks the press of a form's action, which sends the form's fields. */
    public const string FORM_SENT = 'form';

    /** What the plugin's page is given back of a press that was done: the plugin's sentence. */
    public const string DONE = 'pluginActionDone';

    /** The field that marks a form sent from its own page. */
    public const string OWN_PAGE = 'ownPage';

    /**
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /** The name of an action's form on its page, which its refusal names. */
    public static function form(string $action): string
    {
        return self::FORM.'.'.$action;
    }

    /**
     * Press the action.
     *
     * @param  Request  $request  The press, with `action`, `idempotencyKey`, and for a form `form`, `values[<key>]` and `picks[<key>]`.
     * @param  string  $pluginId  The installed plugin's id.
     * @param  string  $sectionKey  The key of the section the action stands in.
     */
    public function __invoke(Request $request, string $pluginId, string $sectionKey): RedirectResponse
    {
        $kept = OpenedFrom::keptOrSent($request);
        $page = $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId, ...$kept]);
        $action = FormInput::filled($request, 'action') ?? '';
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);
        $section = FormInput::filled($request, self::FORM_SENT) === '1' ? $this->api->readPluginSection($pluginId, $sectionKey) : null;
        $fields = $section instanceof PluginSection ? $section->form->fields ?? [] : [];
        $typed = FormInput::named($request, 'values');
        $values = [];
        $picks = [];
        foreach ($fields as $field) {
            if ($field->type === PluginSettingType::Choice) {
                $id = FormInput::named($request, 'picks')[$field->key] ?? '';
                $picks[$field->key] = $id === '' ? null : ['id' => $id, 'name' => self::choiceName($field, $id)];
            } else {
                $values[$field->key] = self::typedAs($field, $typed[$field->key] ?? '');
            }
        }
        $back = FormInput::filled($request, self::OWN_PAGE) === '1'
            ? $this->urls->route('admin.plugins.section', ['pluginId' => $pluginId, 'sectionKey' => $sectionKey, ...$kept])
            : $page;
        $answer = $this->api->invokePluginAction($pluginId, new InvokePluginActionRequest($action, $values === [] ? Omitted::Field : $values, $picks === [] ? Omitted::Field : $picks), $key);
        if ($answer instanceof PluginActionResult) {
            // The plugin's sentence is its own and stands in its sections, which the press redraws, not in the page's notice.
            $this->outcome->keep(self::DONE, ['message' => $answer->message]);

            return $this->outcome->shown($request, $page, ShowPlugin::SECTIONS);
        }
        $secrets = array_map(static fn (PluginFormField $field): string => 'values.'.$field->key, array_values(array_filter($fields, static fn (PluginFormField $field): bool => $field->secret)));

        return $this->responses->refused($answer, 'invokePluginAction', $back, new ReauthenticationFor(['pluginId' => $pluginId], $request), [
            'values' => array_diff_key($typed, array_flip(array_map(static fn (string $name): string => substr($name, 7), $secrets))),
            ...($key === null ? [] : [IdempotencyKeys::FIELD => $key]),
        ], self::form($action));
    }

    /**
     * What was typed, as the type the field declares: text where it does not read as that type; null for an emptied field.
     *
     * @param  PluginFormField  $field  The field.
     * @param  string  $text  What was typed, or `1` or empty for a yes or no.
     */
    private static function typedAs(PluginFormField $field, #[\SensitiveParameter] string $text): string|int|float|bool|null
    {
        $wholeNumber = FormInput::wholeNumberOf($text);

        return match (true) {
            $field->type === PluginSettingType::Boolean => $text === '1',
            $text === '' => null,
            $field->type === PluginSettingType::Integer && $wholeNumber !== null => $wholeNumber,
            $field->type === PluginSettingType::Number && is_numeric($text) => (float) $text,
            default => $text,
        };
    }

    /**
     * The name of a choice of a field, by its id; the id itself where the field holds no such choice, which the API then refuses.
     *
     * @param  PluginFormField  $field  The field.
     * @param  string  $id  The choice's id.
     */
    private static function choiceName(PluginFormField $field, string $id): string
    {
        foreach ($field->choices as $choice) {
            if ($choice->id === $id) {
                return $choice->name;
            }
        }

        return $id;
    }
}
