<?php

namespace Elcreator\aAnalytics\Integrations;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;

/**
 * The aFina outbox consumer `aanalytics/conversions.v1`, as a plain mapper: aFina's consumer
 * interface is not referenced here, so the class that registers with aFina's outbox (and calls
 * {@see consume()}) is still to be written against it.
 *
 * - `PaymentCaptured` -> event `afina.payment_captured`, value = amount
 * - `PaymentRefunded` -> event `afina.payment_refunded`, value = -amount (lowers goal value sums)
 * - `PaymentFailed`   -> signal `payment_failed` (card-testing input)
 *
 * A message is `{type, payload}` (also `event`/`name` and `data`); the type may carry a
 * namespace (`afina.PaymentCaptured`, `Vendor\Events\PaymentCaptured`). The amount is `amount`
 * in major units, else `amount_minor` / 100. Kept props: `order_local_id` (the join with the
 * beacon session, later), `currency`, `provider`.
 */
final class AFina
{
    public const CONSUMER = 'aanalytics/conversions.v1';

    public const EVENTS = [
        'PaymentCaptured' => 'afina.payment_captured',
        'PaymentRefunded' => 'afina.payment_refunded',
    ];

    public const FAILED = 'PaymentFailed';

    public const SIGNAL_FAILED = 'payment_failed';

    /**
     * @return array{event: string, props: array<string, string>, value: float|null}|array{signal: string, context: array<string, mixed>}|null
     */
    public static function map(mixed $message): ?array
    {
        $type = Conversions::field($message, ['type', 'event', 'name']);
        $type = is_string($type) ? (string) preg_replace('/^.*[.\\\\\/]/', '', $type) : '';
        $data = Conversions::field($message, ['payload', 'data']);
        $data = is_array($data) || is_object($data) ? $data : $message;

        if (!isset(self::EVENTS[$type]) && $type !== self::FAILED) {
            return null;
        }

        $props = [];

        foreach (['order_local_id' => 64, 'currency' => 8, 'provider' => 40] as $key => $max) {
            $value = Conversions::field($data, [$key]);

            if (is_scalar($value) && (string) $value !== '') {
                $props[$key] = BeaconPayload::string((string) $value, $max);
            }
        }

        if (isset($props['currency'])) {
            $props['currency'] = strtoupper($props['currency']);
        }

        if ($type === self::FAILED) {
            $ip = Conversions::field($data, ['ip', 'client_ip']);

            return ['signal' => self::SIGNAL_FAILED, 'context' => array_filter(['ip' => is_string($ip) ? $ip : null, 'severity' => 1, 'source' => 'afina'] + $props, static fn ($v) => $v !== null)];
        }

        $amount = self::amount($data);

        return [
            'event' => self::EVENTS[$type],
            'props' => $props,
            'value' => $amount === null ? null : ($type === 'PaymentRefunded' ? -abs($amount) : $amount),
        ];
    }

    /** Handle one outbox message; true when it meant something to aAnalytics. */
    public static function consume(mixed $message): bool
    {
        try {
            $mapped = self::map($message);

            if ($mapped === null) {
                return false;
            }

            if (isset($mapped['signal'])) {
                (new Signals())->record($mapped['signal'], $mapped['context']);
            } else {
                Events::emit($mapped['event'], $mapped['props'] !== [] ? $mapped['props'] : null, $mapped['value']);
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function amount(mixed $data): ?float
    {
        $major = Conversions::field($data, ['amount']);

        if (is_numeric($major)) {
            return BeaconPayload::eventValue((float) $major);
        }

        $minor = Conversions::field($data, ['amount_minor']);

        return is_numeric($minor) ? BeaconPayload::eventValue(((float) $minor) / 100) : null;
    }
}
