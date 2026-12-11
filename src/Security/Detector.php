<?php

namespace Elcreator\aAnalytics\Security;

/**
 * A detector turns new signals into score changes. It has a weight (the points of one finding)
 * and a half-life: an actor's score is the sum of its evidence deltas, each halved every
 * half-life of the detector that wrote it ({@see Scorer::score()}).
 *
 * `observe()` gets the whole pass ({@see Batch}) rather than one signal, because bursts,
 * distributed logins and thresholds need the other rows; a simple detector extends
 * {@see SignalDetector} and judges one actor's signals at a time.
 */
interface Detector
{
    /** `aa_actor_evidence.detector`, also the key under `security.detectors`. */
    public function name(): string;

    public function weight(): int;

    /** Seconds after which a delta of this detector counts half. */
    public function halfLife(): int;

    public function enabled(): bool;

    /** @return list<ScoreDelta> */
    public function observe(Batch $batch): array;
}
