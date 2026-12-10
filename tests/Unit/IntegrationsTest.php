<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\aAnalyticsServiceProvider;
use Elcreator\aAnalytics\Integrations\AFina;
use Elcreator\aAnalytics\Integrations\Conversions;
use Elcreator\aAnalytics\Rollup\Day;
use Elcreator\aAnalytics\Rollup\Runner;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\VisitorHash;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->app['config']->set(Config::KEY, require aanalyticsPath('config/aAnalytics.php'));
    $this->events = new Dispatcher($this->app);
    $this->app->instance('events', $this->events);
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00'));
    $provider = new aAnalyticsServiceProvider($this->app);
    $provider->register();
    $provider->boot();
});

afterEach(function () {
    Carbon::setTestNow();
});

function aanalyticsShopRequest(): Request
{
    $request = Request::create('http://example.com/checkout', 'POST', [], [], [], [
        'REMOTE_ADDR' => '203.0.113.50',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0',
    ]);
    $container = Illuminate\Container\Container::getInstance();
    $container->instance(Request::class, $request);
    $container->alias(Request::class, 'request');

    return $request;
}

it('listens once per dispatcher and needs no sibling package', function () {
    Conversions::register($this->events);

    expect($this->events->getListeners(Conversions::SCOMMERCE_ORDER))->toHaveCount(1)
        ->and($this->events->getListeners('evolution.OnSocialAuthLogin'))->toHaveCount(1)
        ->and($this->events->getListeners('afina.WebhookRejected'))->toHaveCount(1)
        ->and(class_exists('Seiger\sCommerce\sCommerce', false))->toBeFalse();

    // Garbage order payloads write nothing; nothing throws.
    foreach ([Conversions::SCOMMERCE_ORDER, Conversions::SCOMMERCE_PAYMENT, 'afina.PaymentAttemptRefused'] as $event) {
        $this->events->dispatch($event, ['nonsense']);
        $this->events->dispatch($event, [null]);
        $this->events->dispatch($event);
    }

    aanalyticsRunDeferred();

    expect(Capsule::table('aa_events')->count())->toBe(0);
});

it('turns sCommerce orders and payment changes into conversions with value and no personal data', function () {
    aanalyticsShopRequest();
    $this->app['config']->set(Config::KEY . '.goals', [
        'order' => ['type' => 'server', 'event' => 'scommerce.order'],
        'paid' => ['type' => 'server', 'event' => 'scommerce.payment', 'props' => ['status' => 'paid']],
    ]);

    $this->events->dispatch(Conversions::SCOMMERCE_ORDER, [['order' => ['id' => 77, 'cost' => '149.90', 'currency' => 'eur', 'email' => 'a@b.test', 'phone' => '+100']]]);
    $this->events->dispatch(Conversions::SCOMMERCE_ORDER, [(object) ['id' => 78, 'total' => 20, 'address' => 'Street 1']]);
    $this->events->dispatch(Conversions::SCOMMERCE_PAYMENT, [['order' => (object) ['id' => 77, 'cost' => 149.9, 'currency' => 'EUR'], 'status' => 'paid']]);
    $this->events->dispatch(Conversions::SCOMMERCE_PAYMENT, [['order_id' => 78, 'total' => 20, 'payment_status' => 'failed']]);

    expect(Capsule::table('aa_events')->count())->toBe(0);

    aanalyticsRunDeferred();
    $rows = Capsule::table('aa_events')->orderBy('id')->get();

    expect($rows)->toHaveCount(4)
        ->and($rows[0]->name)->toBe('scommerce.order')
        ->and((float) $rows[0]->value)->toBe(149.9)
        ->and(json_decode($rows[0]->props, true))->toBe(['order_id' => '77', 'currency' => 'EUR'])
        ->and(strlen((string) $rows[0]->visitor))->toBe(8)
        ->and(json_decode($rows[1]->props, true))->toBe(['order_id' => '78'])
        ->and((float) $rows[1]->value)->toBe(20.0)
        ->and($rows[2]->name)->toBe('scommerce.payment')
        ->and(json_decode($rows[2]->props, true))->toBe(['order_id' => '77', 'currency' => 'EUR', 'status' => 'paid'])
        ->and(json_decode($rows[3]->props, true))->toBe(['order_id' => '78', 'status' => 'failed'])
        ->and(implode(' ', $rows->pluck('props')->all()))->not->toContain('@')->not->toContain('Street');

    (new Runner())->recompute('default', '2026-12-08');
    $goals = Capsule::table(Day::table('goals'))->get()->keyBy('goal');

    expect((int) $goals['order']->conversions)->toBe(2)
        ->and(round((float) $goals['order']->value_sum, 2))->toBe(169.9)
        ->and((int) $goals['paid']->conversions)->toBe(1)
        ->and(round((float) $goals['paid']->value_sum, 2))->toBe(149.9);
});

it('turns aSocial sign-ins into events, hashing the payload client without storing it', function () {
    aanalyticsShopRequest();

    $this->events->dispatch('evolution.OnSocialAuthLogin', [['provider' => 'google', 'ip' => '198.51.100.20', 'user_agent' => 'UA-social', 'email' => 'x@y.test', 'user_id' => 9]]);
    $this->events->dispatch('evolution.OnSocialAuthLink', [['provider' => 'github']]);
    $this->events->dispatch('evolution.OnSocialAuthEmailVerified', [[]]);
    aanalyticsRunDeferred();
    $rows = Capsule::table('aa_events')->orderBy('id')->get();

    expect($rows->pluck('name')->all())->toBe(['asocial.login', 'asocial.link', 'asocial.email_verified'])
        ->and(json_decode($rows[0]->props, true))->toBe(['provider' => 'google'])
        ->and($rows[0]->visitor)->toBe(VisitorHash::make('198.51.100.20', 'UA-social', 'default', new DateTimeImmutable('2026-12-08 10:00:00')))
        ->and($rows[1]->visitor)->toBe(VisitorHash::make('203.0.113.50', 'Mozilla/5.0 (X11; Linux x86_64) Gecko/20100101 Firefox/133.0', 'default', new DateTimeImmutable('2026-12-08 10:00:00')))
        ->and($rows[2]->props)->toBeNull();
});

it('maps aFina outbox messages: captured adds value, refunded lowers it, failed is a signal', function () {
    $captured = AFina::map(['type' => 'afina.PaymentCaptured', 'payload' => ['amount_minor' => 1999, 'currency' => 'usd', 'order_local_id' => 'A-1', 'card_last4' => '4242']]);
    $refunded = AFina::map((object) ['event' => 'Vendor\Events\PaymentRefunded', 'data' => ['amount' => '5.50', 'order_local_id' => 'A-1']]);
    $failed = AFina::map(['type' => 'PaymentFailed', 'payload' => ['ip' => '192.0.2.4', 'provider' => 'stripe']]);

    expect($captured)->toBe(['event' => 'afina.payment_captured', 'props' => ['order_local_id' => 'A-1', 'currency' => 'USD'], 'value' => 19.99])
        ->and($refunded)->toBe(['event' => 'afina.payment_refunded', 'props' => ['order_local_id' => 'A-1'], 'value' => -5.5])
        ->and($failed)->toBe(['signal' => AFina::SIGNAL_FAILED, 'context' => ['ip' => '192.0.2.4', 'severity' => 1, 'source' => 'afina', 'provider' => 'stripe']])
        ->and(AFina::map(['type' => 'OrderShipped']))->toBeNull()
        ->and(AFina::map('nonsense'))->toBeNull();
});

it('consumes aFina messages in a worker and writes signals for aFina webhook events', function () {
    $this->app->console = true;

    expect(AFina::consume(['type' => 'PaymentCaptured', 'payload' => ['amount' => 30, 'order_local_id' => 'B-2']]))->toBeTrue()
        ->and(AFina::consume(['type' => 'PaymentFailed', 'payload' => ['ip' => '192.0.2.4']]))->toBeTrue()
        ->and(AFina::consume(['type' => 'Unknown']))->toBeFalse();

    $this->events->dispatch('afina.WebhookRejected', [['ip' => '192.0.2.9', 'provider' => 'paypal', 'reason' => 'bad signature', 'secret' => 'x']]);
    $this->events->dispatch('afina.PaymentAttemptRefused', [['client_ip' => '192.0.2.10']]);

    $event = Capsule::table('aa_events')->first();
    $signals = Capsule::table('aa_signals')->orderBy('id')->get();

    expect((float) $event->value)->toBe(30.0)
        ->and($event->visitor)->toBeNull()
        ->and($signals->pluck('kind')->all())->toBe(['payment_failed', 'afina_webhook_rejected', 'afina_payment_refused'])
        ->and(inet_ntop($signals[1]->ip))->toBe('192.0.2.9')
        ->and(json_decode($signals[1]->detail, true))->toBe(['source' => 'afina', 'provider' => 'paypal', 'reason' => 'bad signature'])
        ->and(inet_ntop($signals[2]->ip))->toBe('192.0.2.10');
});
