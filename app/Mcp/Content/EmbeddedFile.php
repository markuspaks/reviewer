<?php

namespace App\Mcp\Content;

use InvalidArgumentException;
use Laravel\Mcp\Server\Concerns\HasMeta;
use Laravel\Mcp\Server\Contracts\Content;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tool;

/**
 * A file in a tool answer, as an MCP embedded resource: for files that are neither text nor an image an agent can
 * look at (a PDF, a spreadsheet, an archive). The client decides what to do with it, usually saving it for the agent.
 */
class EmbeddedFile implements Content
{
    use HasMeta;

    public function __construct(protected string $data, protected string $uri, protected string $mimeType)
    {
    }

    public function toTool(Tool $tool): array
    {
        return $this->toArray();
    }

    public function toPrompt(Prompt $prompt): array
    {
        return $this->toArray();
    }

    public function toResource(Resource $resource): array
    {
        throw new InvalidArgumentException('An embedded file may not be used in resources.');
    }

    public function __toString(): string
    {
        return $this->uri;
    }

    public function toArray(): array
    {
        return $this->mergeMeta([
            'type' => 'resource',
            'resource' => ['uri' => $this->uri, 'mimeType' => $this->mimeType, 'blob' => base64_encode($this->data)],
        ]);
    }
}
