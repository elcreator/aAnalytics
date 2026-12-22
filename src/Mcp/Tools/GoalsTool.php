<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('analytics.goals')]
#[IsReadOnly]
#[Description('Read-only. Every configured goal with conversions, visitors, value and conversion rate for a day range, plus the configured funnels with their step counts.')]
final class GoalsTool extends AnalyticsTool
{
    public const TOOL = 'analytics.goals';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return $this->range($schema);
    }
}
