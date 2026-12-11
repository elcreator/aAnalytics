<?php

namespace Elcreator\aAnalytics\Mcp;

use Elcreator\aAnalytics\Api\ApiException;
use Elcreator\aAnalytics\Api\Operations;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An MCP tool over {@see Operations::run()}.
 *
 * eMCP runs the call as the token owner, checks {@see permission()} before the tool runs and
 * hides the tool from managers without it; Operations checks it again. Each subclass names its
 * tool twice (the `#[Name]` attribute eMCP reads, the `TOOL` constant Operations reads); a test
 * keeps them equal. Loaded only when eMCP is installed ({@see Registration}).
 */
abstract class AnalyticsTool extends Tool implements RequiresPermission
{
    public const TOOL = '';

    public static function permission(): string|array
    {
        return Operations::permission(static::TOOL);
    }

    public function handle(Request $request): ResponseFactory
    {
        try {
            return Response::structured(Operations::run(static::TOOL, $request->all()));
        } catch (ApiException $e) {
            throw ValidationException::withMessages($e->errors ?: [$e->error => $e->getMessage()]);
        }
    }

    /** @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema> the range arguments every report tool takes */
    protected function range(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()->description('today, 7d, 30d (default) or 90d; ignored when from/to are given'),
            'from' => $schema->string()->description('First day, Y-m-d (local site time)'),
            'to' => $schema->string()->description('Last day, Y-m-d; at most today, at most 366 days after from'),
            'site' => $schema->string()->description('Site key on a multi-site install (default: the current site)'),
            'limit' => $schema->integer()->description('Rows per list, 1-100 (default 20)'),
        ];
    }
}
