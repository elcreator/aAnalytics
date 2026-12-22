<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.events')]
#[IsReadOnly]
#[Description('Read-only. Custom and automatic events (download, outbound, mailto, tel, form and the site\'s own) for a day range: name, doc_id, count, visitors, value_sum. Human visitors only.')]
final class EventsTool extends AnalyticsTool
{
    public const TOOL = 'analytics.events';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema);
    }
}
