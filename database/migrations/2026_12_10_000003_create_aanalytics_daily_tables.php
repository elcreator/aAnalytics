<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Daily rollups (`aa_<name>_daily`), kept indefinitely.
 *
 * Each row is one (day, site_key, dimensions) tuple. The dimensions are folded into
 * `dim_hash` (BINARY(8)) so the upsert key stays short on MySQL whatever the dimensions are;
 * the dimension columns themselves are NOT NULL with defaults and are what reports group by.
 */
return new class extends Migration {
    public function up(): void
    {
        // Site totals per day: visitors cannot be summed from the dimension rows (one visitor, many pages).
        $this->create('totals', function (Blueprint $table) {
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('bounces')->default(0);
            $table->unsignedBigInteger('engaged_ms')->default(0);
        }, []);

        $this->create('pages', function (Blueprint $table) {
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('path', 1024)->default('');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->unsignedInteger('entries')->default(0);
            $table->unsignedInteger('exits')->default(0);
            $table->unsignedInteger('bounces')->default(0);
            $table->unsignedBigInteger('engaged_ms')->default(0);
            // Pageviews that scrolled at least 25/50/75/100 % of the page (cumulative).
            foreach ([25, 50, 75, 100] as $depth) {
                $table->unsignedInteger('scroll_' . $depth)->default(0);
            }
        }, ['doc_id']);

        $this->create('sources', function (Blueprint $table) {
            $table->string('channel', 32)->default('');
            $table->string('ref_host', 191)->default('');
            $table->string('utm_source', 191)->default('');
            $table->string('utm_medium', 191)->default('');
            $table->string('utm_campaign', 191)->default('');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            // First touch (the session's first pageview) and last touch (its last external arrival).
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('last_sessions')->default(0);
        }, ['channel']);

        $this->create('devices', function (Blueprint $table) {
            $table->string('device', 16)->default('');
            $table->string('browser', 32)->default('');
            $table->string('os', 32)->default('');
            $table->string('screen_class', 8)->default('');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
        }, ['device']);

        $this->create('geo', function (Blueprint $table) {
            $table->char('country', 2)->default('');
            $table->string('lang', 16)->default('');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('visitors')->default(0);
        }, ['country']);

        $this->create('events', function (Blueprint $table) {
            $table->string('name', 64)->default('');
            $table->unsignedInteger('doc_id')->default(0);
            $table->unsignedInteger('count')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->decimal('value_sum', 18, 4)->default(0);
        }, ['name']);

        $this->create('goals', function (Blueprint $table) {
            $table->string('goal', 64)->default('');
            $table->unsignedInteger('conversions')->default(0);
            $table->unsignedInteger('visitors')->default(0);
            $table->decimal('value_sum', 18, 4)->default(0);
        }, ['goal']);

        // Exact p75 per metric / device / page; device `*` = all devices, path `*` (doc 0) = the whole site.
        $this->create('vitals', function (Blueprint $table) {
            $table->string('metric', 8)->default('');
            $table->string('device', 16)->default('');
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('path', 1024)->default('');
            $table->unsignedInteger('samples')->default(0);
            $table->double('p75')->default(0);
            $table->unsignedInteger('good')->default(0);
            $table->unsignedInteger('needs_improvement')->default(0);
            $table->unsignedInteger('poor')->default(0);
            // LCP rows of a page: its most frequent LCP resource, the largest transfer size and
            // the median rendered / natural width seen for it.
            $table->string('element', 16)->default('');
            $table->string('resource', 200)->default('');
            $table->unsignedInteger('bytes')->default(0);
            $table->unsignedInteger('width')->default(0);
            $table->unsignedInteger('natural_width')->default(0);
        }, ['metric']);

        // Every hit flagged as a bot (beacon, server and security rows), plus `no-js` visitors.
        $this->create('bots', function (Blueprint $table) {
            $table->string('bot_kind', 32)->default('');
            $table->string('bot_name', 64)->default('');
            $table->string('bot_check', 8)->default('');
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('visitors')->default(0);
        }, ['bot_kind']);

        // Bot hits per page: the most scraped pages.
        $this->create('bot_pages', function (Blueprint $table) {
            $table->unsignedInteger('doc_id')->default(0);
            $table->string('path', 1024)->default('');
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('ai_hits')->default(0);
        }, ['doc_id']);

        $this->create('security', function (Blueprint $table) {
            $table->string('kind', 48)->default('');
            $table->unsignedTinyInteger('severity')->default(0);
            $table->unsignedInteger('signals')->default(0);
            $table->unsignedInteger('ips')->default(0);
            $table->unsignedInteger('subnets')->default(0);
        }, ['kind']);
    }

    public function down(): void
    {
        foreach (['totals', 'pages', 'sources', 'devices', 'geo', 'events', 'goals', 'vitals', 'bots', 'bot_pages', 'security'] as $name) {
            Schema::dropIfExists('aa_' . $name . '_daily');
        }
    }

    /**
     * @param callable(Blueprint): void $columns dimensions and metrics
     * @param list<string> $lead the dimension reports filter on most, indexed with the day
     */
    private function create(string $name, callable $columns, array $lead): void
    {
        $table = 'aa_' . $name . '_daily';

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $t) use ($table, $columns, $lead) {
            $p = DB::getTablePrefix() . $table;

            $t->bigIncrements('id');
            $t->date('day');
            $t->string('site_key', 64)->default('default');
            $t->binary('dim_hash', 8, true);

            $columns($t);

            $t->unique(['day', 'site_key', 'dim_hash'], "{$p}_key");
            $t->index(array_merge(['site_key'], $lead, ['day']), "{$p}_lead");
        });
    }
};
