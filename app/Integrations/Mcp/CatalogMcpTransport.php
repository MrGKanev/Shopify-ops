<?php

namespace App\Integrations\Mcp;

use Laravel\Mcp\Client\Transport\HttpTransport;
use stdClass;

class CatalogMcpTransport extends HttpTransport
{
    public function __construct(string $url, private readonly string $profileUrl)
    {
        parent::__construct($url);
    }

    /** @param array<string, string> $headers */
    public function send(string $message, array $headers = []): void
    {
        $payload = json_decode($message, false, 512, JSON_THROW_ON_ERROR);
        $payload->params ??= new stdClass;
        $payload->params->arguments ??= new stdClass;
        $payload->params->arguments->meta ??= new stdClass;
        $payload->params->arguments->meta->{'ucp-agent'} = (object) ['profile' => $this->profileUrl];

        parent::send(json_encode($payload, JSON_THROW_ON_ERROR), $headers);
    }
}
