<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.vitals')]
#[IsReadOnly]
#[Description('Read-only. Core Web Vitals (p75 by nearest rank, from sampled real visits): summary per metric, daily trend, p75 per document/template/device, the worst pages with their LCP element or slowest interaction, and images slowing pages. Pooled figures reach back only as far as raw samples are kept (`clamped` = true when the range was cut).')]
final class VitalsTool extends AnalyticsTool
{
    public const TOOL = 'analytics.vitals';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema) + [
            'metric' => $schema->string()->description('LCP (default), INP, CLS, FCP or TTFB'),
            'device' => $schema->string()->description('desktop, mobile or tablet (default: all)'),
            'group' => $schema->string()->description('document (default), template or device'),
        ];
    }
}
