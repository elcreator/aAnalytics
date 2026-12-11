<?php

use Carbon\Carbon;
use Elcreator\aAnalytics\Support\Salt;
use Elcreator\aAnalytics\Support\SiteKey;
use Elcreator\aAnalytics\Support\VisitorHash;
use Illuminate\Database\Capsule\Manager as Capsule;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    Salt::forget();
});

afterEach(function () {
    Carbon::setTestNow();
    Salt::forget();
});

const AANALYTICS_UA = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';

it('is stable within a day and 8 bytes long', function () {
    $now = new DateTimeImmutable('2026-12-10 09:00:00');

    $a = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default', $now);
    $b = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default', $now->modify('+10 hours'));

    expect(strlen($a))->toBe(8)
        ->and($b)->toBe($a)
        ->and(VisitorHash::make('::ffff:203.0.113.7', AANALYTICS_UA, 'default', $now))->toBe($a);
});

it('differs per site, IP and user agent', function () {
    $now = new DateTimeImmutable('2026-12-10 09:00:00');
    $base = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default', $now);

    expect(VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'shop', $now))->not->toBe($base)
        ->and(VisitorHash::make('203.0.113.8', AANALYTICS_UA, 'default', $now))->not->toBe($base)
        ->and(VisitorHash::make('203.0.113.7', AANALYTICS_UA . ' x', 'default', $now))->not->toBe($base);
});

it('cannot link a visitor across days, and the old day cannot be recomputed after aa:salt', function () {
    Carbon::setTestNow('2026-12-10 23:50:00');
    $monday = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default');
    $mondaySalt = Salt::current();

    Carbon::setTestNow('2026-12-11 00:10:00');
    expect(aanalyticsRunCommand('aa:salt')[0])->toBe(0);

    $tuesday = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default');
    $salts = Capsule::table('aa_salts')->pluck('salt', 'day')->all();

    expect($tuesday)->not->toBe($monday)
        ->and(array_keys($salts))->toBe(['2026-12-11'])
        ->and($salts['2026-12-11'])->not->toBe($mondaySalt);

    // Whatever salt is still stored, the Monday hash is out of reach.
    foreach ($salts as $salt) {
        $site = 'default';
        $ip = inet_pton('203.0.113.7');
        $guess = substr(hash('sha256', $salt . pack('n', strlen($site)) . $site . pack('n', strlen($ip)) . $ip . AANALYTICS_UA, true), 0, 8);

        expect($guess)->not->toBe($monday)->and($guess)->toBe($tuesday);
    }
});

it('does not hash the IP without the secret salt', function () {
    $hash = VisitorHash::make('203.0.113.7', AANALYTICS_UA, 'default', new DateTimeImmutable('2026-12-10 09:00:00'));
    $site = 'default';
    $ip = inet_pton('203.0.113.7');
    $unsalted = substr(hash('sha256', pack('n', strlen($site)) . $site . pack('n', strlen($ip)) . $ip . AANALYTICS_UA, true), 0, 8);

    expect($hash)->not->toBe($unsalted)
        ->and(str_contains($hash, $ip))->toBeFalse()
        ->and(strlen(Salt::current(new DateTimeImmutable('2026-12-10 09:00:00'))))->toBe(32);
});

it('creates one random salt per day and keeps it on repeated rotation', function () {
    $day = new DateTimeImmutable('2026-12-10 12:00:00');

    $first = Salt::rotate($day);
    $salt = Salt::current($day);
    $second = Salt::rotate($day);

    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and(Salt::current($day))->toBe($salt)
        ->and(Capsule::table('aa_salts')->count())->toBe(1);

    Salt::rotate(new DateTimeImmutable('2026-12-12 12:00:00'));

    expect(Capsule::table('aa_salts')->pluck('day')->all())->toBe(['2026-12-12'])
        ->and(Salt::current(new DateTimeImmutable('2026-12-12 12:00:00')))->not->toBe($salt);
});

it('uses the site key from sMultisite only when present, else default', function () {
    expect(SiteKey::current())->toBe('default')
        ->and(SiteKey::normalise(' shop-1 '))->toBe('shop-1')
        ->and(SiteKey::normalise('<script>'))->toBe('script')
        ->and(SiteKey::normalise('***'))->toBe('default')
        ->and(strlen(SiteKey::normalise(str_repeat('a', 100))))->toBe(64);

    AanalyticsTestCore::$config = ['check_sMultisite' => true, 'site_key' => 'shop'];

    // The sMultisite class is not installed in the test core, so the flag alone changes nothing.
    expect(SiteKey::current())->toBe('default');

    if (!class_exists('Seiger\\sMultisite\\Models\\sMultisite')) {
        eval('namespace Seiger\\sMultisite\\Models; final class sMultisite {}');
    }

    expect(SiteKey::current())->toBe('shop');

    AanalyticsTestCore::$config = ['check_sMultisite' => false, 'site_key' => 'shop'];

    expect(SiteKey::current())->toBe('default');
});
