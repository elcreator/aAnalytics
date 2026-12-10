<?php

use Elcreator\aAnalytics\Support\DbSessionStore;
use Elcreator\aAnalytics\Support\SessionStore;
use Elcreator\aAnalytics\Support\Sessions;
use Illuminate\Database\Capsule\Manager as Capsule;

beforeEach(function () {
    $this->app = aanalyticsBoot();
    $this->visitor = "\x00\xff\x01\x02\x03\x04\x05\x06";
    $this->t0 = new DateTimeImmutable('2026-12-10 10:00:00');
});

it('keeps one session while hits come within 30 minutes', function () {
    $first = Sessions::touch($this->visitor, 'default', $this->t0, ['doc_id' => 1, 'path' => '/']);
    $second = Sessions::touch($this->visitor, 'default', $this->t0->modify('+29 minutes'), ['doc_id' => 5, 'path' => '/about']);
    $third = Sessions::touch($this->visitor, 'default', $this->t0->modify('+58 minutes'), ['doc_id' => 7, 'path' => '/contact']);

    $row = Capsule::table('aa_sessions_live')->first();

    expect($first['new'])->toBeTrue()
        ->and(strlen($first['id']))->toBe(8)
        ->and($second)->toBe(['id' => $first['id'], 'new' => false])
        ->and($third['id'])->toBe($first['id'])
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(1)
        ->and((int) $row->hits)->toBe(3)
        ->and((int) $row->entry_doc_id)->toBe(1)
        ->and($row->exit_path)->toBe('/contact')
        ->and($row->last_seen)->toBe('2026-12-10 10:58:00');
});

it('starts a new session after 30 minutes of inactivity', function () {
    $first = Sessions::touch($this->visitor, 'default', $this->t0);
    $second = Sessions::touch($this->visitor, 'default', $this->t0->modify('+31 minutes'));

    expect($second['new'])->toBeTrue()
        ->and($second['id'])->not->toBe($first['id']);
});

it('separates visitors and sites', function () {
    $a = Sessions::touch($this->visitor, 'default', $this->t0);
    $b = Sessions::touch("\x01" . substr($this->visitor, 1), 'default', $this->t0);
    $c = Sessions::touch($this->visitor, 'shop', $this->t0);

    expect($b['id'])->not->toBe($a['id'])
        ->and($c['new'])->toBeTrue()
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(3);
});

it('gives no session to a hit without a visitor hash', function () {
    expect(Sessions::touch(null, 'default', $this->t0))->toBeNull()
        ->and(Sessions::touch('', 'default', $this->t0))->toBeNull()
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(0);
});

it('purges sessions idle for more than 30 minutes', function () {
    Sessions::touch($this->visitor, 'default', $this->t0);
    Sessions::touch("\x09" . substr($this->visitor, 1), 'default', $this->t0->modify('+40 minutes'));

    expect(Sessions::purge($this->t0->modify('+45 minutes')))->toBe(1)
        ->and(Capsule::table('aa_sessions_live')->count())->toBe(1);
});

it('uses a bound store and falls back to the table for anything else', function () {
    expect(Sessions::store())->toBeInstanceOf(DbSessionStore::class);

    $this->app->instance(Sessions::BINDING, new stdClass());
    expect(Sessions::store())->toBeInstanceOf(DbSessionStore::class);

    $fake = new class implements SessionStore {
        public array $calls = [];

        public function touch(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout, array $hit = []): array
        {
            $this->calls[] = [$siteKey, $timeout];

            return ['id' => 'xxxxxxxx', 'new' => true];
        }

        public function find(string $siteKey, string $visitor, DateTimeInterface $at, int $timeout): ?string
        {
            return null;
        }

        public function purge(DateTimeInterface $now, int $timeout): int
        {
            return 0;
        }
    };
    $this->app->instance(Sessions::BINDING, $fake);

    expect(Sessions::touch($this->visitor, 'shop', $this->t0))->toBe(['id' => 'xxxxxxxx', 'new' => true])
        ->and($fake->calls)->toBe([['shop', 1800]]);
});

it('finds the open session of a visitor without extending it', function () {
    $first = Sessions::touch($this->visitor, 'default', $this->t0);
    $before = Capsule::table('aa_sessions_live')->value('last_seen');

    expect(Sessions::find($this->visitor, 'default', $this->t0->modify('+10 minutes')))->toBe($first['id'])
        ->and(Capsule::table('aa_sessions_live')->value('last_seen'))->toBe($before)
        ->and(Sessions::find($this->visitor, 'default', $this->t0->modify('+31 minutes')))->toBeNull()
        ->and(Sessions::find($this->visitor, 'shop', $this->t0))->toBeNull()
        ->and(Sessions::find(null))->toBeNull();
});
