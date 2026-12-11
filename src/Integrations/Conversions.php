<?php

namespace Elcreator\aAnalytics\Integrations;

use Elcreator\aAnalytics\Collect\BeaconPayload;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Soft adapters that turn other packages' string events into aAnalytics events (and so into
 * goals) or signals. No class of a sibling is referenced; payloads are read tolerantly as
 * arrays or objects, and only whitelisted fields are kept (ids, statuses, currencies: never
 * names, addresses, e-mails or tokens).
 *
 * - sCommerce: `sCommerce.OrderCreated` -> `scommerce.order` (value = order total) and
 *   `sCommerce.OrderPaymentStatusChanged` -> `scommerce.payment` (value = total, prop `status`),
 *   two names so one order is never counted twice by one goal.
 * - aSocial: `OnSocialAuthLogin` / `OnSocialAuthLink` / `OnSocialAuthEmailVerified` (CMS events)
 *   -> `asocial.login` / `asocial.link` / `asocial.email_verified` with the `provider`; the
 *   payload's `ip` and `user_agent` only feed the visitor hash.
 * - aFina: `afina.WebhookRejected` and `afina.PaymentAttemptRefused` -> signals; its outbox
 *   messages go through {@see AFina}.
 * - aVoucher: `aVoucher.CodeRejected` -> `voucher_rejected` signal (reason only, never the code).
 *
 * Registered once per dispatcher in every context (orders and webhooks arrive in the manager
 * and in workers too); handlers return nothing and swallow errors.
 */
final class Conversions
{
    public const SCOMMERCE_ORDER = 'sCommerce.OrderCreated';

    public const SCOMMERCE_PAYMENT = 'sCommerce.OrderPaymentStatusChanged';

    /** CMS event => aAnalytics event name. */
    public const ASOCIAL = [
        'evolution.OnSocialAuthLogin' => 'asocial.login',
        'evolution.OnSocialAuthLink' => 'asocial.link',
        'evolution.OnSocialAuthEmailVerified' => 'asocial.email_verified',
    ];

    /** aFina string event => signal kind. */
    public const AFINA_SIGNALS = [
        'afina.WebhookRejected' => 'afina_webhook_rejected',
        'afina.PaymentAttemptRefused' => 'afina_payment_refused',
    ];

    public const VOUCHER_EVENT = 'aVoucher.CodeRejected';

    /** Signal kind of a rejected voucher code (scored by CodeGuessing); the code itself is never kept. */
    public const VOUCHER_SIGNAL = 'voucher_rejected';

    /** @var \WeakMap<Dispatcher, true>|null */
    private static ?\WeakMap $registered = null;

    public static function register(Dispatcher $events): void
    {
        self::$registered ??= new \WeakMap();

        if (isset(self::$registered[$events])) {
            return;
        }

        self::$registered[$events] = true;

        $events->listen(self::SCOMMERCE_ORDER, [self::class, 'orderCreated']);
        $events->listen(self::SCOMMERCE_PAYMENT, [self::class, 'paymentChanged']);

        foreach (self::ASOCIAL as $event => $name) {
            $events->listen($event, static function (...$args) use ($name): void {
                self::social($name, $args);
            });
        }

        foreach (self::AFINA_SIGNALS as $event => $kind) {
            $events->listen($event, static function (...$args) use ($kind): void {
                self::afinaSignal($kind, $args);
            });
        }

        $events->listen(self::VOUCHER_EVENT, static function (...$args): void {
            self::softSignal(self::VOUCHER_SIGNAL, $args, 'avoucher', ['ip' => ['ip', 'client_ip'], 'path' => ['path', 'url'], 'reason' => ['reason', 'status']]);
        });
    }

    public static function orderCreated(mixed ...$args): void
    {
        try {
            $order = self::order($args);

            if ($order !== null) {
                Events::emit('scommerce.order', self::orderProps($order), self::total($order));
            }
        } catch (\Throwable) {
            // The order is placed whatever happens here.
        }
    }

    public static function paymentChanged(mixed ...$args): void
    {
        try {
            $payload = self::first($args);
            $order = self::order($args);
            $status = self::field($payload, ['payment_status', 'status', 'new_status']) ?? ($order !== null ? self::field($order, ['payment_status', 'status']) : null);

            if ($order === null && $status === null) {
                return;
            }

            $props = ($order !== null ? self::orderProps($order) : []) + ['status' => self::text($status, 40)];
            Events::emit('scommerce.payment', array_filter($props, static fn ($v) => $v !== ''), $order !== null ? self::total($order) : null);
        } catch (\Throwable) {
            // Same.
        }
    }

    /** @param list<mixed> $args */
    public static function social(string $name, array $args): void
    {
        try {
            $payload = self::first($args);
            $provider = self::text(self::field($payload, ['provider', 'driver', 'service']), 40);

            Events::emit($name, $provider !== '' ? ['provider' => $provider] : null, null, [
                'ip' => self::field($payload, ['ip']),
                'ua' => self::field($payload, ['user_agent', 'ua']),
            ]);
        } catch (\Throwable) {
            // A sign-in is never stopped by analytics.
        }
    }

    /** @param list<mixed> $args */
    public static function afinaSignal(string $kind, array $args): void
    {
        self::softSignal($kind, $args, 'afina', ['ip' => ['ip', 'client_ip'], 'path' => ['path', 'url'], 'provider' => ['provider', 'gateway'], 'reason' => ['reason', 'code']]);
    }

    /**
     * A sibling's string event -> one signal with only the whitelisted fields (`$fields`:
     * context key => payload names to try).
     *
     * @param list<mixed> $args
     * @param array<string, list<string>> $fields
     */
    public static function softSignal(string $kind, array $args, string $source, array $fields): void
    {
        try {
            $payload = self::first($args);
            $context = ['severity' => 1, 'source' => $source];

            foreach ($fields as $key => $names) {
                $value = self::field($payload, $names);

                if (is_string($value) && $value !== '') {
                    $context[$key] = $key === 'ip' ? $value : self::text($value, 120);
                }
            }

            (new Signals())->record($kind, $context);
        } catch (\Throwable) {
            // The sibling's answer goes out anyway.
        }
    }

    /** @param list<mixed> $args the order: the payload's `order`, else the payload itself when it has an id */
    private static function order(array $args): mixed
    {
        $payload = self::first($args);
        $order = self::field($payload, ['order']);

        if ($order !== null && (is_array($order) || is_object($order))) {
            return $order;
        }

        return self::field($payload, ['id', 'order_id']) !== null ? $payload : null;
    }

    /** @return array<string, string> */
    private static function orderProps(mixed $order): array
    {
        return array_filter([
            'order_id' => self::text(self::field($order, ['id', 'order_id']), 40),
            'currency' => strtoupper(self::text(self::field($order, ['currency']), 8)),
        ], static fn ($v) => $v !== '');
    }

    private static function total(mixed $order): ?float
    {
        $value = self::field($order, ['cost', 'total', 'total_cost', 'amount', 'sum']);

        return is_numeric($value) ? BeaconPayload::eventValue((float) $value) : null;
    }

    /** The single payload argument (array or object), else the argument list as a map. */
    private static function first(array $args): mixed
    {
        if (count($args) === 1 && (is_array($args[0]) || is_object($args[0]))) {
            return $args[0];
        }

        return Events::payload($args, ['order', 'status']);
    }

    /** First present key of an array, an object with `toArray()`/`getAttribute()`, or public properties. */
    public static function field(mixed $source, array $keys): mixed
    {
        if (is_object($source) && !($source instanceof \ArrayAccess) && method_exists($source, 'toArray')) {
            try {
                $array = $source->toArray();
                $source = is_array($array) ? $array : $source;
            } catch (\Throwable) {
                // Read properties instead.
            }
        }

        foreach ($keys as $key) {
            if ((is_array($source) || $source instanceof \ArrayAccess) && isset($source[$key])) {
                return $source[$key];
            }

            if (is_object($source) && isset($source->{$key})) {
                return $source->{$key};
            }
        }

        return null;
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? BeaconPayload::string((string) $value, $max) : '';
    }
}
