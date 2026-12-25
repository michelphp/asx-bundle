<?php

namespace Michel\AsxBundle;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Calls the API of another application behind ASX (AsxApiGateway). Needs symfony/http-client.
//   $client = new AsxApiClient($httpClient, 'https://other.app/api', $key);
//   $users = $client->call('GET', '/api/users', ['page' => 1]);
final class AsxApiClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $url,
        private readonly string $key,
        private readonly int $timeout = 30,
    ) {
    }

    /**
     * @return mixed "data" of the answer, or the content of the file
     * @throws AsxApiException call refused, or API unreachable
     */
    public function call(string $method, string $route, array $query = [], array $data = []): mixed
    {
        try {
            $response = $this->http->request('POST', $this->url, [
                'headers' => [AsxApiGateway::KEY_HEADER => $this->key],
                'json' => ['v' => AsxResponse::VERSION, 'route' => $route, 'method' => $method, 'query' => $query, 'data' => $data],
                'timeout' => $this->timeout,
                // A redirect would send the key somewhere else
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
            $type = $response->getHeaders(false)['content-type'][0] ?? '';
        } catch (ExceptionInterface $e) {
            throw new AsxApiException(0, 'unreachable', $e->getMessage(), null, $e);
        }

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
