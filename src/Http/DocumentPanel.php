<?php

namespace Elcreator\aAnalytics\Http;

use Elcreator\aAnalytics\Reports\DocumentStats;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\Permissions;
use Illuminate\Container\Container;

/**
 * The "Analytics" tab of the document form (`OnDocFormRender`). The core echoes every listener's
 * string inside `#documentPane`, within the document's `<form name="mutate">`, so the markup is a
 * `tab-page` registered with the core's `tpSettings` and holds no form and no named input (it
 * would be saved with the document). Nothing for a new document, without `aanalytics`, or on any
 * error: the document form must always open.
 */
final class DocumentPanel
{
    public const TAB_ID = 'tabAanalytics';

    public static function handle($params = []): ?string
    {
        try {
            $id = is_array($params) && is_numeric($params['id'] ?? null) ? (int) $params['id'] : 0;

            if ($id <= 0 || !evo()->hasPermission(Permissions::VIEW)) {
                return null;
            }

            return self::render($id);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function render(int $docId, ?\DateTimeInterface $now = null): string
    {
        $t = static fn (string $key, array $replace = []): string => Lang::get($key, $replace);

        return Container::getInstance()->make('view')->make('aAnalytics::document', [
            't' => $t,
            'tabId' => self::TAB_ID,
            's' => DocumentStats::build($docId, $now),
        ])->render();
    }
}
