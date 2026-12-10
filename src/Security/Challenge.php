<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Support\Config;

/**
 * The challenge responder: a challenged actor's next login must pass a check; front pages are
 * never interrupted.
 *
 * - `turnstile`: aCloudflare's Turnstile pipe is on the login pipeline and checks every login
 *   on its own, so there is nothing to add.
 * - `captcha`: the core captcha (`use_captcha`) for that request. The core checks it in
 *   `LogInOut::simpleLogin()` before the pipeline runs, so {@see forceCaptcha()} flips the
 *   setting while the manager boots; {@see LoginPipe} checks the session word again for logins
 *   that do not go through that controller.
 * - `pow`: {@see ProofOfWork}, the last resort (no GD for the captcha image).
 */
final class Challenge
{
    public const TURNSTILE_PIPE = 'Elcreator\\aCloudflare\\Security\\TurnstilePipe';

    public const CAPTCHA_FIELD = 'captcha_code';

    public static function method(): string
    {
        $method = Config::securityChallengeMethod();

        if ($method !== 'auto') {
            return $method;
        }

        if (self::turnstileInstalled()) {
            return 'turnstile';
        }

        return function_exists('imagecreatetruecolor') ? 'captcha' : 'pow';
    }

    /** aCloudflare's pipe on `cms.auth.pipeline` (`*` or `login`), by its string name. */
    public static function turnstileInstalled(): bool
    {
        try {
            $pipeline = config('cms.auth.pipeline', []);
            $pipeline = is_array($pipeline) ? $pipeline : [];

            if ($pipeline !== [] && array_is_list($pipeline)) {
                $pipeline = ['*' => $pipeline];
            }

            $pipes = [...(array) ($pipeline['*'] ?? []), ...(array) ($pipeline['login'] ?? [])];

            return in_array(self::TURNSTILE_PIPE, $pipes, true) && class_exists(self::TURNSTILE_PIPE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** In the manager, before the login form or its POST: a challenged client gets the core captcha. */
    public static function forceCaptcha(?string $ip): bool
    {
        try {
            if (!Config::securityResponder('challenge') || self::method() !== 'captcha') {
                return false;
            }

            $decision = Guard::decide($ip);

            if ($decision === null || $decision['state'] !== Policy::CHALLENGE) {
                return false;
            }

            $evo = evo();

            if (!method_exists($evo, 'setConfig')) {
                return false;
            }

            $evo->setConfig('use_captcha', 1);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the current login request passed the check of `$method`; the Turnstile pipe
     * judges by itself, so that method always passes here.
     *
     * @param array<string, mixed> $input the request's input
     */
    public static function passed(string $method, string $ip, array $input, ?array $session = null): bool
    {
        $session ??= $_SESSION ?? [];

        return match ($method) {
            'turnstile' => true,
            'captcha' => isset($session['veriword'], $input[self::CAPTCHA_FIELD]) && is_scalar($input[self::CAPTCHA_FIELD])
                && (string) $session['veriword'] !== '' && hash_equals((string) $session['veriword'], (string) $input[self::CAPTCHA_FIELD]),
            'pow' => is_string($input[ProofOfWork::FIELD] ?? null) && ProofOfWork::verify($input[ProofOfWork::FIELD], $ip),
            default => false,
        };
    }
}
