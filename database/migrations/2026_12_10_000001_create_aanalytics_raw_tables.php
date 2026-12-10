<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Raw streams: aa_hits, aa_events, aa_vitals, aa_signals.
 *
 * Partition-ready for `aa:partitions` (RANGE (TO_DAYS(ts))): `ts` is DATETIME, not TIMESTAMP
 * (MySQL refuses TO_DAYS on a TIMESTAMP partition key), there are no foreign keys, and on
 * MySQL/MariaDB the primary key is (id, ts) because every unique key must hold the partition
 * column. SQLite and other drivers keep the plain auto-increment key.
 *
 * Visitor and session hashes are BINARY(8), IPs VARBINARY(16) (v4 and v6 packed); both are
 * BLOB on SQLite. No raw IP outside aa_signals.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->create('aa_hits', function (Blueprint $table, string $p) {
            $table->string('source', 8)->default('beacon');
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('path', 1024)->default('');
            $table->string('query_redacted', 1024)->default('');
            $table->unsignedSmallInteger('status')->default(200);
            $table->binary('visitor', 8, true)->nullable();
            $table->binary('session', 8, true)->nullable();
            $table->string('ref_host', 191)->default('');
            $table->string('ref_path', 512)->default('');
            $table->string('channel', 32)->default('');
            foreach (['source', 'medium', 'campaign', 'term', 'content'] as $utm) {
                $table->string('utm_' . $utm, 191)->default('');
            }
            $table->string('device', 16)->default('');
            $table->string('browser', 32)->default('');
            $table->string('os', 32)->default('');
            $table->char('country', 2)->default('');
            $table->string('lang', 16)->default('');
            $table->string('screen_class', 8)->default('');
            $table->boolean('is_bot')->default(false);
            $table->string('bot_kind', 32)->default('');
            $table->string('bot_name', 64)->default('');
            // Reverse-DNS check of a claimed crawler (aa:verify-bots): '' unknown, ok, fail.
            $table->string('bot_check', 8)->default('');
            $table->unsignedInteger('engaged_ms')->default(0);
            $table->unsignedTinyInteger('scroll_pct')->default(0);
            // Client beacon id of a pageview: the later engagement beacon updates the hit by it.
            $table->string('beacon', 40)->nullable();

            $table->index(['doc_id', 'ts'], "{$p}_doc_ts");
            $table->index(['session'], "{$p}_session");
            $table->index(['beacon'], "{$p}_beacon");
        });

        $this->create('aa_events', function (Blueprint $table, string $p) {
            $table->binary('visitor', 8, true)->nullable();
            $table->binary('session', 8, true)->nullable();
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('name', 64);
            $table->json('props')->nullable();
            $table->decimal('value', 15, 4)->nullable();

            $table->index(['name', 'ts'], "{$p}_name_ts");
        });

        $this->create('aa_vitals', function (Blueprint $table, string $p) {
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('path', 1024)->default('');
            $table->string('metric', 8);
            $table->double('value');
            $table->string('rating', 20)->default('');
            $table->string('device', 16)->default('');
            $table->json('attribution')->nullable();

            $table->index(['metric', 'ts'], "{$p}_metric_ts");
            $table->index(['doc_id', 'ts'], "{$p}_doc_ts");
        });

        $this->create('aa_signals', function (Blueprint $table, string $p) {
            $table->binary('ip', 16)->nullable();
            $table->string('subnet', 64)->default('');
            $table->string('kind', 48);
            $table->unsignedTinyInteger('severity')->default(0);
            $table->string('method', 10)->default('');
            $table->string('path', 1024)->default('');
            $table->binary('ua_hash', 8, true)->nullable();
            $table->json('detail')->nullable();
            $table->string('origin', 8)->default('hook');

            $table->index(['ip', 'ts'], "{$p}_ip_ts");
            $table->index(['subnet', 'ts'], "{$p}_subnet_ts");
            $table->index(['kind', 'ts'], "{$p}_kind_ts");
        });
    }

    public function down(): void
    {
        foreach (['aa_signals', 'aa_vitals', 'aa_events', 'aa_hits'] as $name) {
            Schema::dropIfExists($name);
        }
    }

    /** @param callable(Blueprint, string): void $columns gets the prefixed table name for index names */
    private function create(string $name, callable $columns): void
    {
        if (Schema::hasTable($name)) {
            return;
        }

        $partitionable = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create($name, function (Blueprint $table) use ($name, $columns, $partitionable) {
            $p = DB::getTablePrefix() . $name;

            $table->bigIncrements('id');
            $table->dateTime('ts');
            $table->string('site_key', 64)->default('default');

            $columns($table, $p);

            $table->index(['ts'], "{$p}_ts");
            $table->index(['site_key', 'ts'], "{$p}_site_ts");

            if ($partitionable) {
                $table->primary(['id', 'ts'], "{$p}_pk");
            }
        });
    }
};
