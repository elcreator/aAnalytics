<?php

namespace Elcreator\aAnalytics\Support;

/**
 * EVO manager permissions. Security data holds raw IPs for a short retention, so seeing it is a
 * separate key from viewing analytics; changing settings or responses needs the manage key.
 */
final class Permissions
{
    public const GROUP = 'aAnalytics';

    public const VIEW = 'aanalytics';
    public const SECURITY = 'aanalytics_security';
    public const MANAGE = 'aanalytics_manage';

    /** @var array<string, array{name: string, lang_key: string}> */
    public const ALL = [
        self::VIEW => ['name' => 'View analytics', 'lang_key' => 'aAnalytics::global.permission_view'],
        self::SECURITY => ['name' => 'View security signals and actors', 'lang_key' => 'aAnalytics::global.permission_security'],
        self::MANAGE => ['name' => 'Manage analytics settings and security responses', 'lang_key' => 'aAnalytics::global.permission_manage'],
    ];

    /** What the Administrator role (id 1) gets on install. */
    public const ADMINISTRATOR_DEFAULTS = [self::VIEW, self::SECURITY, self::MANAGE];
}
