<?php

namespace Elcreator\aAnalytics\Capture;

use Latte\Compiler\Nodes\AuxiliaryNode;
use Latte\Extension;
use Latte\Runtime\Html;

// Loaded only where Latte is installed (aLatteX): this file declares nothing without it.
if (!class_exists(Extension::class)) {
    return;
}

/**
 * `{aaBeacon}` (a tag) and `{aaBeacon()}` / `{aaBeacon($id)}` (a function) for templates aLatteX
 * renders, including aPhalcon takeover pages, where the CMS events do not fire. Attached by the
 * provider when aLatteX resolves its engine.
 */
final class LatteExtension extends Extension
{
    public const NAME = 'aaBeacon';

    public function getTags(): array
    {
        return [
            self::NAME => static fn () => new AuxiliaryNode(static fn () => 'echo \\' . Beacon::class . '::tag();'),
        ];
    }

    public function getFunctions(): array
    {
        return [self::NAME => static fn (?int $docId = null): Html => new Html(Beacon::tag($docId))];
    }
}
