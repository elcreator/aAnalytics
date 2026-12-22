<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.sources')]
#[IsReadOnly]
#[Description('Read-only. Where visitors came from for a day range: sources grouped by `by` (channel, ref_host, utm_source, utm_medium, utm_campaign; default channel + ref_host), sessions per channel by first and last touch, and UTM campaigns. Channels: direct, organic, paid, social, email, referral, internal.')]
final class SourcesTool extends AnalyticsTool
{
    public const TOOL = 'analytics.sources';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema) + [
            'by' => $schema->string()->description('Comma-separated dimensions: channel, ref_host, utm_source, utm_medium, utm_campaign'),
        ];
    }
}
