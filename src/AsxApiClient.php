<?php

namespace Michel\AsxBundle;

use Michel\HttpClient\HttpClient;

// Calls the API of another application behind ASX (AsxApiGateway). Needs michel/httpclient.
//   $client = new AsxApiClient('https://other.app/api', $key);
//   $users = $client->call('GET', '/api/users', ['page' => 1]);
final class AsxApiClient
{
    private readonly HttpClient $httpClient;

    public function __construct(
        private readonly string $url,
        string $key,
        int $timeout = 30,
    ) {
        $this->httpClient = new HttpClient([
            'user_agent' => 'AsxApiClient',
            'timeout' => $timeout,
            // A redirect would send the key somewhere else
            'max_redirects' => 0,
            'headers' => [
                AsxApiGateway::KEY_HEADER => $key,
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * @return mixed "data" of the answer, or the content of the file
     * @throws AsxApiException call refused, or API unreachable
     */
    public function call(string $method, string $route, array $query = [], array $data = []): mixed
    {
        $envelope = ['v' => AsxResponse::VERSION, 'route' => $route, 'method' => $method, 'query' => $query, 'data' => $data];
        try {
            $body = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $response = $this->httpClient->fetch($this->url, ['method' => 'POST', 'body' => $body]);
        } catch (\JsonException|\LogicException $e) {
            throw new AsxApiException(0, 'unreachable', $e->getMessage(), null, $e);
        }

        $status = $response->getStatusCode();
        $content = $response->getBody();
        // The case of the header names depends on the server
        $headers = array_change_key_case($response->getHeaders());
        $type = $headers['content-type'] ?? '';

        if ($status === 200 && !str_contains($type, 'json') && !str_starts_with($type, 'text/html')) {
            return $content;
        }

        $envelope = json_decode($content, true);
        if (!is_array($envelope) || ($envelope['v'] ?? null) !== AsxResponse::VERSION) {
            throw new AsxApiException($status, 'invalid_answer', 'The API did not answer with an ASX envelope (HTTP '.$status.').');
        }
        if ($envelope['error'] !== null) {
            throw new AsxApiException($status, $envelope['error']['code'], $envelope['error']['message'], $envelope['error']['details'] ?? null);
        }

        return $envelope['data'];
    }
}
