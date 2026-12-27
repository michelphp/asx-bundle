<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpFoundation\JsonResponse;

// Normalized JSON envelope of the ASX protocol (see assets/asx.js): always HTTP 200,
// the business status travels in "status", never an HTTP redirect
final class AsxResponse extends JsonResponse
{
    // Protocol version, checked by the client
    public const VERSION = 1;

    private array $envelope = [
        'v' => self::VERSION,
        'status' => 200,
        'route' => null,
        'title' => null,
        'layout' => null,
        'blocks' => null,
        'redirect' => null,
        'messages' => [],
        'errors' => null,
        'data' => null,
        'events' => [],
    ];

    public function __construct(array $envelope = [])
    {
        parent::__construct(null, 200);
        $this->envelope = array_replace($this->envelope, $envelope);
        $this->refresh();
    }

    // Rendered screen: HTML blocks put into the [data-block] of the client
    // $route null: the client keeps the screen of its history
    public static function page(?string $route, ?string $title, ?string $layout, array $blocks, int $status = 200): self
    {
        return new self(['status' => $status, 'route' => $route, 'title' => $title, 'layout' => $layout, 'blocks' => $blocks]);
    }

    // Internal redirect: the client replays the request on this route
    public static function redirect(string $route, array $query = [], string $method = 'GET', array $data = []): self
    {
        // (object): an empty array stays a JSON object {} and not []
        return new self(['redirect' => ['route' => $route, 'method' => $method, 'query' => (object) $query, 'data' => (object) $data]]);
    }

    // Raw data (mobile app, JS components)
    public static function data(mixed $data, int $status = 200): self
    {
        return new self(['status' => $status, 'data' => $data]);
    }

    // Failure: business status + error message
    public static function failure(int $status, string $message): self
    {
        return (new self(['status' => $status]))->withMessage('error', $message);
    }

    public function withMessage(string $type, string $text): self
    {
        $this->envelope['messages'][] = ['type' => $type, 'text' => $text];
        return $this->refresh();
    }

    // Form errors: field name => list of messages ("" = global error)
    public function withErrors(array $errors): self
    {
        $this->envelope['errors'] = array_merge($this->envelope['errors'] ?? [], $errors);
        return $this->refresh();
    }

    public function withEvent(string $name, mixed $detail = null): self
    {
        $this->envelope['events'][] = ['name' => $name, 'detail' => $detail];
        return $this->refresh();
    }

    // Business status (422 for an invalid form...), distinct from the HTTP status, always 200
    public function withStatus(int $status): self
    {
        $this->envelope['status'] = $status;
        return $this->refresh();
    }

    // Debug information (profiler link...), added in dev only
    public function withDebug(array $debug): self
    {
        $this->envelope['debug'] = $debug;
        return $this->refresh();
    }

    public function getEnvelope(): array
    {
        return $this->envelope;
    }

    private function refresh(): self
    {
        $this->setData($this->envelope);
        return $this;
    }
}
