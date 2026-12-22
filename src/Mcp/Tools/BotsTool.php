<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.bots')]
#[IsReadOnly]
#[Description('Read-only. Bot traffic for a day range: hits by class (search, seo, ai, social, monitor, feed, library, headless, other, no-js), by bot name and verification result (ok = reverse DNS confirmed, fail = impersonator), AI crawlers, the most scraped pages and, with aCloudflare, edge pageviews against counted humans.')]
final class BotsTool extends AnalyticsTool
{
    public const TOOL = 'analytics.bots';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema);
    }
}
