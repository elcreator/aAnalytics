<?php

namespace Elcreator\aAnalytics\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only facts about Evo documents for the content reports: titles, parents, templates, TV
 * values and the tree. Hits store `doc_id`, so a renamed alias keeps its history; everything else
 * is looked up here at report time, never stored.
 *
 * Parents come from the core's alias listing (`getAliasListing()`, cached per request and
 * DB-backed), then `getParentIds()`, then `site_content`. `getParentIds()` alone is not enough:
 * it reads the alias listing property, which is empty until something primed it.
 */
final class Documents
{
    /** Deepest tree walked; deeper documents are cut off rather than looped forever. */
    public const MAX_DEPTH = 32;

    /** @var array<int, int> */
    private static array $parents = [];

    public static function reset(): void
    {
        self::$parents = [];
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{id: int, title: string, parent: int, template: int, alias: string}>
     */
    public static function meta(array $ids): array
    {
        $ids = self::ids($ids);

        if ($ids === [] || !self::hasTable('site_content')) {
            return [];
        }

        $out = [];

        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (DB::table('site_content')->select(['id', 'pagetitle', 'parent', 'template', 'alias'])->whereIn('id', $chunk)->get() as $row) {
                    $out[(int) $row->id] = ['id' => (int) $row->id, 'title' => (string) $row->pagetitle, 'parent' => (int) $row->parent, 'template' => (int) $row->template, 'alias' => (string) $row->alias];
                    self::$parents[(int) $row->id] = (int) $row->parent;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $out;
    }

    /** @return array<int, string> template id => name (0 is the blank template) */
    public static function templates(array $ids): array
    {
        $ids = self::ids($ids);

        if ($ids === [] || !self::hasTable('site_templates')) {
            return [];
        }

        try {
            return DB::table('site_templates')->whereIn('id', $ids)->pluck('templatename', 'id')->mapWithKeys(static fn ($name, $id) => [(int) $id => (string) $name])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, string> TV name => caption, by name */
    public static function tvs(): array
    {
        if (!self::hasTable('site_tmplvars')) {
            return [];
        }

        try {
            return DB::table('site_tmplvars')->orderBy('name')->pluck('caption', 'name')->map(static fn ($caption) => (string) $caption)->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A TV's values per document. Multi-value TVs (`a||b`) list each value; a document without a
     * stored value gets the TV's default. Null when the TV does not exist.
     *
     * @param list<int> $ids
     * @return array<int, list<string>>|null
     */
    public static function tvValues(string $name, array $ids): ?array
    {
        $ids = self::ids($ids);

        if ($name === '' || !self::hasTable('site_tmplvars') || !self::hasTable('site_tmplvar_contentvalues')) {
            return null;
        }

        try {
            $tv = DB::table('site_tmplvars')->select(['id', 'default_text'])->where('name', $name)->first();

            if ($tv === null) {
                return null;
            }

            $stored = [];

            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (DB::table('site_tmplvar_contentvalues')->select(['contentid', 'value'])->where('tmplvarid', $tv->id)->whereIn('contentid', $chunk)->get() as $row) {
                    $stored[(int) $row->contentid] = (string) $row->value;
                }
            }

            $out = [];

            foreach ($ids as $id) {
                $raw = $stored[$id] ?? (string) ($tv->default_text ?? '');
                // A binding (@EVAL, @SELECT, ...) is code, not a value.
                $raw = str_starts_with(ltrim($raw), '@') ? '' : $raw;
                $values = array_values(array_unique(array_filter(array_map('trim', explode('||', $raw)), static fn ($v) => $v !== '')));
                $out[$id] = $values === [] ? [''] : $values;
            }

            return $out;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<int> ancestors of a document, nearest first, without the site root (0) */
    public static function ancestors(int $id): array
    {
        $out = [];
        $seen = [$id => true];

        while (count($out) < self::MAX_DEPTH && ($id = self::parent($id)) > 0 && !isset($seen[$id])) {
            $out[] = $id;
            $seen[$id] = true;
        }

        return $out;
    }

    /** The parent id; 0 for a root document or when unknown. */
    public static function parent(int $id): int
    {
        if ($id <= 0) {
            return 0;
        }

        if (isset(self::$parents[$id])) {
            return self::$parents[$id];
        }

        $parent = null;

        try {
            $evo = evo();

            if (method_exists($evo, 'getAliasListing')) {
                $listing = $evo->getAliasListing($id);
                $parent = is_array($listing) && isset($listing['parent']) ? (int) $listing['parent'] : null;
            }

            if ($parent === null && method_exists($evo, 'getParentIds')) {
                $parents = (array) $evo->getParentIds($id, 1);
                $parent = isset($parents[$id]) ? (int) $parents[$id] : null;
            }
        } catch (\Throwable) {
            $parent = null;
        }

        if ($parent === null && self::hasTable('site_content')) {
            try {
                $value = DB::table('site_content')->where('id', $id)->value('parent');
                $parent = $value === null ? null : (int) $value;
            } catch (\Throwable) {
                $parent = null;
            }
        }

        return self::$parents[$id] = max(0, (int) $parent);
    }

    /**
     * Children of a document (0 = the site root), in menu order, deleted ones left out.
     *
     * @return list<array{id: int, title: string, isfolder: bool}>
     */
    public static function children(int $parent): array
    {
        if (!self::hasTable('site_content')) {
            return [];
        }

        try {
            return DB::table('site_content')
                ->select(['id', 'pagetitle', 'isfolder'])
                ->where('parent', max(0, $parent))
                ->where('deleted', 0)
                ->orderBy('menuindex')
                ->orderBy('id')
                ->get()
                ->map(static function ($row) use ($parent) {
                    self::$parents[(int) $row->id] = max(0, $parent);

                    return ['id' => (int) $row->id, 'title' => (string) $row->pagetitle, 'isfolder' => (bool) $row->isfolder];
                })
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** The site-relative path the CMS builds for a document now; empty when it cannot tell. */
    public static function currentPath(int $id): string
    {
        try {
            $evo = evo();

            if (!method_exists($evo, 'makeUrl')) {
                return '';
            }

            $url = trim((string) $evo->makeUrl($id, '', '', 'full'));

            if ($url === '') {
                return '';
            }

            $path = (string) parse_url($url, PHP_URL_PATH);

            return $path === '' ? '/' : $path;
        } catch (\Throwable) {
            return '';
        }
    }

    /** @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0)));
    }

    private static function hasTable(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }
}
