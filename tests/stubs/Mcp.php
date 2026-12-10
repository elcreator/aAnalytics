<?php

/*
 * Test stand-ins for eMCP's contracts and the few laravel/mcp classes the tools touch. Loaded
 * with require_once inside the tests that need them; the real registry name is never defined,
 * so a test can still see the package without eMCP.
 */

namespace EvolutionCMS\eMCP\Contracts {
    interface ToolProvider
    {
        public function server(): string;

        public function tools(): array;
    }

    interface WritesSite
    {
    }

    interface DestructiveSite extends WritesSite
    {
    }

    interface RequiresPermission
    {
        public static function permission(): string|array;
    }
}

namespace Laravel\Mcp {
    class Request
    {
        public function __construct(private array $arguments = [])
        {
        }

        public function all(): array
        {
            return $this->arguments;
        }
    }

    class ResponseFactory
    {
        public function __construct(public readonly array $structured)
        {
        }
    }

    class Response
    {
        public static function structured(array $content): ResponseFactory
        {
            return new ResponseFactory($content);
        }
    }
}

namespace Laravel\Mcp\Server {
    abstract class Tool
    {
    }
}
