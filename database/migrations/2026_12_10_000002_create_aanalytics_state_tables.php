<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * State: actors and their evidence, annotations, daily salts, live sessions, cookie-mode
 * identities, manager-made goals, bot verification results, the rollup watermarks and the
 * claimed beacon ids.
 */
return new class extends Migration {
    public function up(): void
    {
        // Per-IP / per-subnet state; `key` is the packed IP in hex or the subnet in CIDR form.
        $this->create('aa_actors', function (Blueprint $table, string $p) {
            $table->string('key', 64)->primary("{$p}_pk");
            $table->string('kind', 8)->default('ip');
            $table->dateTime('first_seen');
            $table->dateTime('last_seen');
            $table->integer('score')->default(0);
            $table->dateTime('score_at')->nullable();
            $table->json('counters')->nullable();
            $table->string('status', 16)->default('observe');
            $table->dateTime('status_until')->nullable();
            $table->string('verified_bot', 32)->default('');
            $table->string('edge_ref', 191)->default('');
            $table->string('note', 255)->default('');

            $table->index(['status', 'status_until'], "{$p}_status");
            $table->index(['score'], "{$p}_score");
            $table->index(['last_seen'], "{$p}_last_seen");
        });

        $this->create('aa_actor_evidence', function (Blueprint $table, string $p) {
            $table->bigIncrements('id');
            $table->string('actor_key', 64);
            $table->dateTime('ts');
            $table->string('detector', 48);
            $table->integer('delta')->default(0);
            $table->json('evidence')->nullable();

            $table->index(['actor_key', 'ts'], "{$p}_actor_ts");
            $table->index(['ts'], "{$p}_ts");
        });

        $this->create('aa_annotations', function (Blueprint $table, string $p) {
            $table->bigIncrements('id');
            $table->dateTime('ts');
            $table->string('site_key', 64)->default('default');
            $table->string('kind', 16)->default('note');
            $table->string('text', 255)->default('');
            $table->json('meta')->nullable();

            $table->index(['site_key', 'ts'], "{$p}_site_ts");
        });

        // Rotated daily; yesterday's salt is deleted, so a visitor hash cannot be recomputed.
        $this->create('aa_salts', function (Blueprint $table, string $p) {
            $table->date('day')->primary("{$p}_pk");
            $table->binary('salt', 32, true);
        });

        $this->create('aa_sessions_live', function (Blueprint $table, string $p) {
            $table->string('site_key', 64)->default('default');
            $table->binary('session', 8, true);
            $table->binary('visitor', 8, true)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('last_seen');
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('entry_doc_id')->default(0);
            $table->string('entry_path', 1024)->default('');
            $table->unsignedInteger('exit_doc_id')->default(0);
            $table->string('exit_path', 1024)->default('');
            $table->string('channel', 32)->default('');
            $table->char('country', 2)->default('');
            $table->string('device', 16)->default('');
            $table->boolean('is_bot')->default(false);
            $table->unsignedInteger('engaged_ms')->default(0);

            $table->primary(['site_key', 'session'], "{$p}_pk");
            // Support\DbSessionStore finds a visitor's open session by this.
            $table->index(['site_key', 'visitor', 'last_seen'], "{$p}_visitor");
            $table->index(['last_seen'], "{$p}_last_seen");
        });

        // One row per accepted beacon id: a retried beacon finds its id taken and is skipped.
        // A separate table because a unique key on the partitioned raw tables must include `ts`.
        $this->create('aa_beacons', function (Blueprint $table, string $p) {
            $table->string('beacon', 40)->primary("{$p}_pk");
            $table->dateTime('ts');

            $table->index(['ts'], "{$p}_ts");
        });

        // Cookie mode only: anonymous cookie id -> known user.
        $this->create('aa_identities', function (Blueprint $table, string $p) {
            $table->string('visitor_cookie', 64)->primary("{$p}_pk");
            $table->unsignedInteger('user_id');
            $table->dateTime('linked_at');

            $table->index(['user_id'], "{$p}_user");
        });

        // Goals made on the manager's Goals tab (config goals are not stored). `rule` holds the
        // matcher fields of Goals\Goals::normalise(): path, doc_id, template, event, props.
        $this->create('aa_goals', function (Blueprint $table, string $p) {
            $table->bigIncrements('id');
            $table->string('key', 64);
            $table->string('label', 191)->default('');
            $table->string('type', 16)->default('pageview');
            $table->json('rule')->nullable();
            $table->decimal('value', 15, 4)->nullable();
            $table->dateTime('created_at');
            $table->unsignedInteger('created_by')->nullable();

            $table->unique(['key'], "{$p}_key");
        });

        // aa:verify-bots cache: one reverse-DNS + forward check per IP (`actor_key` as in aa_actors:
        // the packed IP in hex). Holds IPs, so it is pruned with the security rows.
        $this->create('aa_bot_checks', function (Blueprint $table, string $p) {
            $table->string('actor_key', 64)->primary("{$p}_pk");
            $table->string('bot', 64)->default('');
            $table->string('result', 8)->default('');
            $table->string('host', 255)->default('');
            $table->dateTime('ts');

            $table->index(['ts'], "{$p}_ts");
        });

        // One watermark per rollup: the last raw row folded in.
        $this->create('aa_rollup_state', function (Blueprint $table, string $p) {
            $table->string('name', 64)->primary("{$p}_pk");
            $table->unsignedBigInteger('last_id')->default(0);
            $table->dateTime('last_ts')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['aa_rollup_state', 'aa_bot_checks', 'aa_goals', 'aa_identities', 'aa_beacons', 'aa_sessions_live', 'aa_salts', 'aa_annotations', 'aa_actor_evidence', 'aa_actors'] as $name) {
            Schema::dropIfExists($name);
        }
    }

    /** @param callable(Blueprint, string): void $columns gets the prefixed table name for index names */
    private function create(string $name, callable $columns): void
    {
        if (Schema::hasTable($name)) {
            return;
        }

        Schema::create($name, function (Blueprint $table) use ($name, $columns) {
            $columns($table, DB::getTablePrefix() . $name);
        });
    }
};
