<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\AreaRequirement;
use App\ApiClient\CredentialAccepts;
use App\ApiClient\Document;
use App\ApiClient\Omitted;
use App\ApiClient\Requirement;
use App\ApiClient\RequirementInput;
use App\ApiClient\RequirementType;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The certification form's Requirements (docs/design.md CERT-15), a list of rows (<x-repeater>,
 * admin.certifications.requirementRow): each row a type and the one field that type takes, the agreement by
 * its document for an agreement signed and which credential meets it for a card or badge. The form sends
 * the rows as `requirements[<place>][type]`, `[documentId]` and `[accepts]`, and the hidden field
 * {@see DRAWN} says it drew them, so the list is sent whole only from a form that drew it. A row of an
 * agreement with none chosen is an empty row and is not sent; of every other row only the field its type
 * takes is sent, since with script off every field shows. Whether the list holds an agreement twice or a
 * second ID check is the server's to answer. An area's Requirements (ACC-30) are the same rows, offering
 * two of the types, and their list is an area's own requirements.
 *
 *     RequirementRows::sent($request)  // [['type' => 'identityCheck', 'documentId' => '', 'accepts' => '']]
 */
final class RequirementRows
{
    /** The rows' field, each row's fields named `requirements[<place>][...]`. */
    public const string FIELD = 'requirements';

    /** The hidden field that says the form drew the rows. */
    public const string DRAWN = 'requirementsDrawn';

    /** A row's type. */
    public const string TYPE = 'type';

    /** A row's agreement, by its document's id. */
    public const string DOCUMENT = 'documentId';

    /** Which credential meets a row of a card or badge. */
    public const string ACCEPTS = 'accepts';

    /** The values of an empty row: an agreement not chosen yet, and either credential where the type is changed to a card or badge. */
    public const array BLANK = [self::TYPE => 'agreement', self::DOCUMENT => '', self::ACCEPTS => 'either'];

    /**
     * The rows the form sent that are to be saved, in their order, each with the field its type takes and
     * the others empty. An empty row, and a row whose type or credential this frontend does not know, is
     * left out.
     *
     * @param  Request  $request  The form.
     * @return list<array{type: string, documentId: string, accepts: string}>
     */
    public static function sent(Request $request): array
    {
        $kept = [];
        foreach (FormInput::group($request, self::FIELD) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $type = RequirementType::tryFrom(self::text($row, self::TYPE));
            $document = self::text($row, self::DOCUMENT);
            $accepts = CredentialAccepts::tryFrom(self::text($row, self::ACCEPTS));
            $kept[] = match ($type) {
                RequirementType::Agreement => $document === '' ? null : [self::TYPE => $type->value, self::DOCUMENT => $document, self::ACCEPTS => ''],
                RequirementType::IdentityCheck => [self::TYPE => $type->value, self::DOCUMENT => '', self::ACCEPTS => ''],
                RequirementType::Credential => $accepts === null ? null : [self::TYPE => $type->value, self::DOCUMENT => '', self::ACCEPTS => $accepts->value],
                null => null,
            };
        }

        return array_values(array_filter($kept, static fn (?array $row): bool => $row !== null));
    }

    /**
     * The rows to be saved as the operation takes them.
     *
     * @param  list<array{type: string, documentId: string, accepts: string}>  $rows  The rows, as {@see sent()} gives them.
     * @return list<RequirementInput>
     */
    public static function inputs(array $rows): array
    {
        return array_map(static fn (array $row): RequirementInput => new RequirementInput(
            RequirementType::from($row[self::TYPE]),
            $row[self::DOCUMENT] === '' ? Omitted::Field : $row[self::DOCUMENT],
            $row[self::ACCEPTS] === '' ? Omitted::Field : CredentialAccepts::from($row[self::ACCEPTS]),
        ), $rows);
    }

    /**
     * The rows the form draws, by their place: after a refusal or a press of Add or Remove with script off,
     * what was typed; otherwise the record's own, in order. None where it has none, and the list draws one
     * empty row.
     *
     * @param  list<Requirement|AreaRequirement>  $requirements  The record's own requirements, as read: a certification's, or an area's own; empty for a new one.
     * @param  bool  $typed  Whether the form is drawn again with what was typed.
     * @param  array<array-key, mixed>  $old  The rows as they were typed, from the session; empty where none were.
     * @return array<int, array{type: string, documentId: string, accepts: string}>
     */
    public static function rows(array $requirements, bool $typed, array $old): array
    {
        $rows = [];
        if ($typed) {
            foreach ($old as $place => $row) {
                $row = is_array($row) ? $row : [];
                $rows[(int) $place] = [
                    self::TYPE => self::text($row, self::TYPE, self::BLANK[self::TYPE]),
                    self::DOCUMENT => self::text($row, self::DOCUMENT),
                    self::ACCEPTS => self::text($row, self::ACCEPTS, self::BLANK[self::ACCEPTS]),
                ];
            }

            return $rows;
        }
        foreach ($requirements as $requirement) {
            $accepts = $requirement instanceof Requirement ? $requirement->accepts : null;
            $rows[] = [
                self::TYPE => $requirement->type instanceof RequirementType ? $requirement->type->value : $requirement->type,
                self::DOCUMENT => $requirement->document === null ? '' : $requirement->document->id,
                self::ACCEPTS => $accepts === null ? self::BLANK[self::ACCEPTS] : ($accepts instanceof CredentialAccepts ? $accepts->value : $accepts),
            ];
        }

        return $rows;
    }

    /**
     * The agreements a row may name, by their document's id, by title: those that must be signed and are
     * not retired, but those left out, and any the record requires now that is not among them, so that a row
     * keeps its own. A certification leaves out what an area requires, which is the area's (ACC-30, CERT-15).
     *
     * @param  list<Document>  $agreements  The documents that must be signed, as listDocuments gives them.
     * @param  list<Requirement|AreaRequirement>  $requirements  The record's own requirements, as read; empty for a new one.
     * @param  list<string>  $leftOut  The ids of the documents not offered unless the record requires them now.
     * @return array<string, string> Each title by its document's id.
     */
    public static function choices(array $agreements, array $requirements, array $leftOut = []): array
    {
        $choices = [];
        foreach ($agreements as $agreement) {
            if ($agreement->signing !== null && $agreement->retiredAt === null && ! in_array($agreement->id, $leftOut, true)) {
                $choices[$agreement->id] = $agreement->title;
            }
        }
        foreach ($requirements as $requirement) {
            if ($requirement->document !== null && ! isset($choices[$requirement->document->id])) {
                $choices[$requirement->document->id] = $requirement->document->title;
            }
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);

        return $choices;
    }

    /**
     * One of a row's fields as text, or the fallback where it was not sent as text.
     *
     * @param  array<array-key, mixed>  $row  The row.
     * @param  string  $field  The field.
     * @param  string  $fallback  What stands where it was not sent.
     */
    private static function text(array $row, string $field, string $fallback = ''): string
    {
        $value = $row[$field] ?? null;

        return is_string($value) ? trim($value) : $fallback;
    }
}
