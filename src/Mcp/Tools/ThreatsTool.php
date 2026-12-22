<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('security.threats')]
#[IsReadOnly]
#[Description('Read-only. The application security picture: response mode (observe, suggest, auto), thresholds, counts, the top actors (IPs and subnets with score, state, recommendation) for `filter`, and the newest evidence. Contains raw IP addresses: do not paste them into public places.')]
final class ThreatsTool extends AnalyticsTool
{
    public const TOOL = 'security.threats';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'filter' => $schema->string()->description('all (default), suggested, observe, challenge, block or allow'),
            'limit' => $schema->integer()->description('Actors and evidence rows, 1-100 (default 20)'),
        ];
    }
}
