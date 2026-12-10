<?php

namespace App\Mcp;

use App\Mcp\Content\EmbeddedFile;
use Laravel\Mcp\Response;

/**
 * A response with a file embedded, which Laravel MCP has no response for.
 */
class FileResponse extends Response
{
    public static function file(string $data, string $uri, string $mimeType): static
    {
        return new static(new EmbeddedFile($data, $uri, $mimeType));
    }
}
