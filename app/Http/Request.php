<?php

declare(strict_types=1);

namespace Exqpay\Http;

final class Request
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        public readonly string $rawBody,
        public readonly string $requestId,
        public readonly array $query = []
    ) {
    }

    /** @param array<string, string> $headers */
    public static function fromValues(
        string $method,
        string $path,
        array $headers = [],
        string $rawBody = '',
        ?string $requestId = null,
        array $query = []
    ): self {
        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[strtolower($name)] = trim($value);
        }

        return new self(
            strtoupper(trim($method)),
            self::normalizePath($path),
            $normalizedHeaders,
            $rawBody,
            $requestId ?? bin2hex(random_bytes(16)),
            $query
        );
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_') && is_string($value)) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $isMultipart = str_starts_with(strtolower($headers['content-type'] ?? ''), 'multipart/form-data');
        $maxBodyBytes = $isMultipart ? 44_040_192 : 1_048_576;
        $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? 0, FILTER_VALIDATE_INT);
        if ($contentLength !== false && $contentLength > $maxBodyBytes) {
            throw new RequestTooLargeException();
        }

        $body = file_get_contents('php://input', false, null, 0, $maxBodyBytes + 1);
        if ($body === false) {
            $body = '';
        }
        if (strlen($body) > $maxBodyBytes) {
            throw new RequestTooLargeException();
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $query = [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return self::fromValues(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $headers,
            $body,
            null,
            is_array($query) ? $query : []
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        if ($this->rawBody === '') {
            return [];
        }

        try {
            $decoded = json_decode($this->rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private static function normalizePath(string $path): string
    {
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Invalid request path.');
        }

        $normalized = preg_replace('#/+#', '/', $path);
        if (!is_string($normalized)) {
            throw new \InvalidArgumentException('Invalid request path.');
        }

        return $normalized === '/' ? '/' : rtrim($normalized, '/');
    }
}
