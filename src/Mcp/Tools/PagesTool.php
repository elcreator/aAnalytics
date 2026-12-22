<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.pages')]
#[IsReadOnly]
#[Description('Read-only. Pages by pageviews (doc_id, path, views, visitors, entries, bounces, engaged_ms), landing pages, exit pages and scroll-depth bands for a day range.')]
final class PagesTool extends AnalyticsTool
{
    public const TOOL = 'analytics.pages';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema);
    }
}
