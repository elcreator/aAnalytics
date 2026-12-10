<?php

namespace Elcreator\aAnalytics\Security;

/**
 * One score change for one actor, with the evidence that caused it: becomes one
 * `aa_actor_evidence` row. Evidence holds counts, signal ids, paths, pattern names and hashes;
 * never a password, a body or a full query string.
 */
final class ScoreDelta
{
    /** @param array<string, mixed> $evidence */
    public function __construct(
        public readonly string $actorKey,
        public readonly string $actorKind,
        public readonly string $ip,
        public readonly string $detector,
        public readonly int $delta,
        public readonly array $evidence,
        public readonly string $ts,
    ) {
    }
}
