<?php

declare(strict_types=1);

namespace bapersbw\Http;

/**
 * HTTP response value object. JSON and redirect responses are built with the
 * static factories rather than separate classes.
 */
final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
    ) {
    }

    /**
     * Encode `$data` as JSON. Entities (plain objects) are encoded by their
     * public fields in snake_case, dates as ISO 8601 strings ("2026-10-18T09:30:00+02:00"),
     * backed enums by their value; JsonSerializable objects decide themselves.
     */
    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            json_encode(self::normalize($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    private static function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            $value instanceof \JsonSerializable, $value instanceof \UnitEnum => $value,
            is_array($value) => array_map(self::normalize(...), $value),
            is_object($value) => self::fields($value),
            default => $value,
        };
    }

    /**
     * An entity's public fields with snake_case keys (`displayName` →
     * `display_name`), the API's one JSON naming convention.
     *
     * @return array<string, mixed>
     */
    private static function fields(object $entity): array
    {
        $fields = [];
        foreach (get_object_vars($entity) as $name => $value) {
            $fields[strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name))] = self::normalize($value);
        }

        return $fields;
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                // Set-Cookie is added, not replaced: PHP's session cookie is
                // already queued by session_start()/session_regenerate_id().
                header($name . ': ' . $value, strtolower($name) !== 'set-cookie');
            }
        }

        echo $this->body;
    }
}
