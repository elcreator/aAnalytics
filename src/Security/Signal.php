<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Ip;

/** One `aa_signals` row as the detectors see it: the IP in text form, `detail` decoded. */
final class Signal
{
    /** @param array<string, mixed> $detail */
    public function __construct(
        public readonly int $id,
        public readonly string $ts,
        public readonly string $siteKey,
        public readonly ?string $ip,
        public readonly string $kind,
        public readonly int $severity,
        public readonly string $method,
        public readonly string $path,
        public readonly array $detail,
        public readonly string $origin,
    ) {
    }

    public static function fromRow(object $row): self
    {
        $packed = $row->ip ?? null;
        $ip = is_string($packed) && in_array(strlen($packed), [4, 16], true) ? (inet_ntop($packed) ?: null) : null;
        $detail = is_string($row->detail ?? null) ? json_decode($row->detail, true) : null;

        return new self(
            id: (int) $row->id,
            ts: substr((string) $row->ts, 0, 19),
            siteKey: (string) ($row->site_key ?? ''),
            ip: $ip,
            kind: (string) $row->kind,
            severity: (int) ($row->severity ?? 0),
            method: (string) ($row->method ?? ''),
            path: (string) ($row->path ?? ''),
            detail: is_array($detail) ? $detail : [],
            origin: (string) ($row->origin ?? ''),
        );
    }

    /** @return array{key: string, kind: string}|null the `aa_actors` key of the signal's IP */
    public function actor(): ?array
    {
        return $this->ip !== null ? Ip::actorKey($this->ip) : null;
    }

    /** The visitor hash (hex) a sensor attached, or ''. */
    public function visitor(): string
    {
        $visitor = $this->detail['visitor'] ?? '';

        return is_string($visitor) && preg_match('/^[0-9a-f]{16}$/', $visitor) === 1 ? $visitor : '';
    }

    public function text(string $key): string
    {
        $value = $this->detail[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    public function timestamp(): int
    {
        return (int) strtotime($this->ts);
    }
}
