<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.overview')]
#[IsReadOnly]
#[Description('Read-only. Site traffic for a day range: KPIs (visitors, pageviews, sessions, engagement, bounce rate) with change against the previous period, the daily series, top pages, sources, channels, campaigns, entry/exit pages, scroll depth, devices, browsers, countries, annotations and the last 30 minutes live. Numbers come from daily rollups (up to ~5 minutes behind) and count humans only; bots are in analytics.bots.')]
final class OverviewTool extends AnalyticsTool
{
    public const TOOL = 'analytics.overview';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema);
    }
}
