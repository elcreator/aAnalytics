<?php

namespace Elcreator\aAnalytics\Mcp\Tools;

use Elcreator\aAnalytics\Mcp\AnalyticsTool;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * WritesSite, not DestructiveSite: allow, unblock and most blocks are harmless and undone in the
 * Security tab. Only a block in `auto` mode, which is enforced at once, asks eMCP's per-call
 * destructive permission (Operations::action()).
 */
#[Name('security.action')]
#[Description('Change an actor\'s state as the manager would in the Security tab: allow, challenge, block or unblock an IP or subnet, with a reason (required, stored in the timeline) and an optional ttl in seconds (challenge/block; default from settings, at most 90 days). Look at security.actor first and tell the person what will change. A block while the mode is `auto` needs destructive tools allowed for this call. In `observe` mode the action is recorded but not enforced (`enforced` = false): say so instead of reporting the IP as blocked. Verified bots, allowlisted and manager IPs cannot be challenged or blocked.')]
final class ActionTool extends AnalyticsTool implements WritesSite
{
    public const TOOL = 'security.action';

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'target' => $schema->string()->required()->description('IP address, CIDR subnet or actor key'),
            'action' => $schema->string()->required()->description('allow, challenge, block or unblock'),
            'reason' => $schema->string()->required()->description('Why, in a few words; shown in the actor timeline'),
            'ttl' => $schema->integer()->description('Seconds a challenge or block lasts'),
        ];
    }
}
