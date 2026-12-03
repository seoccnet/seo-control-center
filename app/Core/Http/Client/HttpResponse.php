<?php

declare(strict_types=1);

namespace SeoControlCenter\Core\Http\Client;

final readonly class HttpResponse
{
    /**
     * @param array<string, string> $headers lower-case name => value (repeated values joined with ", ")
     * @param int|null $durationMs total time of the request, when measured
     * @param bool $truncated the body was cut off at the caller's byte limit
     * @param array<string, list<string>> $headerValues lower-case name => every value in order, for
     *        headers that are read one value at a time (X-Robots-Tag applies per crawler)
     */
    public function __construct(
        public int $status,
        public string $body,
        public ?int $retryAfterSeconds = null,
        public array $headers = [],
        public ?int $durationMs = null,
        public bool $truncated = false,
        public array $headerValues = [],
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Every value of a repeated header, in the order received; a single value
     * when the sender set only one.
     *
     * @return list<string>
     */
    public function valuesOf(string $name): array
    {
        $name = strtolower($name);
        if (isset($this->headerValues[$name])) {
            return $this->headerValues[$name];
        }
        $value = $this->headers[$name] ?? null;

        return $value === null ? [] : [$value];
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function json(): ?array
    {
        $data = json_decode($this->body, true, 64);

        return is_array($data) ? $data : null;
    }

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
