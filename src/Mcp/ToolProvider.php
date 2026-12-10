<?php

namespace Elcreator\aAnalytics\Mcp;

use Elcreator\aAnalytics\Mcp\Tools\ActionTool;
use Elcreator\aAnalytics\Mcp\Tools\ActorTool;
use Elcreator\aAnalytics\Mcp\Tools\BotsTool;
use Elcreator\aAnalytics\Mcp\Tools\EventsTool;
use Elcreator\aAnalytics\Mcp\Tools\GoalsTool;
use Elcreator\aAnalytics\Mcp\Tools\OverviewTool;
use Elcreator\aAnalytics\Mcp\Tools\PagesTool;
use Elcreator\aAnalytics\Mcp\Tools\SourcesTool;
use Elcreator\aAnalytics\Mcp\Tools\ThreatsTool;
use Elcreator\aAnalytics\Mcp\Tools\VitalsTool;
use Elcreator\aAnalytics\Support\Config;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;

/**
 * Offers the reports and the security layer to AI agents through eMCP (evolution-cms/emcp), a
 * soft dependency: {@see Registration} loads this class only when eMCP exists.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [
        OverviewTool::class, PagesTool::class, SourcesTool::class, EventsTool::class, GoalsTool::class, VitalsTool::class,
        BotsTool::class, ThreatsTool::class, ActorTool::class, ActionTool::class,
    ];

    public function server(): string
    {
        return Config::mcpServer();
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}
