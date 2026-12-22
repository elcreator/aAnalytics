<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('security.actor')]
#[IsReadOnly]
#[Description('Read-only. One actor (an IP, a /24 or /64 subnet, or an actor key from security.threats) with score, state, expiry, recommendation and its evidence timeline: every score change with the reason, counts and paths that caused it.')]
final class ActorTool extends AnalyticsTool
{
    public const TOOL = 'security.actor';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'target' => $schema->string()->required()->description('IP address, CIDR subnet or actor key'),
        ];
    }
}
