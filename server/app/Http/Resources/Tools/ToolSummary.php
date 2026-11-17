<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Models\Tools\Tool;
use App\Support\PublicId;

/**
 * A tool named in another record's answer (docs/design.md ACC-29), as a tool an event's registrations
 * open or the tool an access check was made at: its id and its name together.
 */
final readonly class ToolSummary
{
    /**
     * @param  PublicId  $id  The tool's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a tool.
     *
     * @param  Tool  $tool  The tool, saved.
     */
    public static function of(Tool $tool): self
    {
        return new self($tool->publicId(), $tool->name);
    }
}
