<?php

namespace Elcreator\aAnalytics\Security;

use Elcreator\aAnalytics\Collect\Buffer;
use Elcreator\aAnalytics\Contract\Events;
use Elcreator\aAnalytics\Contract\Signals;
use Elcreator\aAnalytics\Support\Config;
use Elcreator\aAnalytics\Support\Ip;
use Elcreator\aAnalytics\Support\Lang;
use Elcreator\aAnalytics\Support\SiteKey;

/**
 * A pipe on the core login pipeline (`cms.auth.pipeline`, stage `*`): the core has no
 * failed-login event, so a failure is whatever `$next()` throws (or a falsy answer). The
 * exception is rethrown untouched; a pending second factor is not a failure.
 *
 * Each `login` / `hashLogin` attempt becomes a `login_failed` or `login_ok` signal with the
 * stage and a hash of the username (people type their password into the username field, so
 * not even that is kept in clear). The password and the rest of the attempt are never read.
 * Remember-me logins (`loginById`) are left out. Signals are buffered and written after the
 * response, like every other.
 *
 * No `implements`: Illuminate\Pipeline needs only `handle()`, and a core without the auth
 * contracts must still load this class.
 */
final class LoginPipe
{
    public const FAILED = 'login_failed';

    public const OK = 'login_ok';

    public const ORIGIN = 'login';

    public const CORE_PIPELINE = 'EvolutionCMS\\Auth\\LoginPipeline';

    private const SKIPPED_STAGES = ['loginById'];

    /** Put this pipe first under `*` of `cms.auth.pipeline`, once; a flat list is read as `*`, as the core does. */
    public static function install(mixed $config): void
    {
        if (!Config::securityLoginPipe() || !class_exists(self::CORE_PIPELINE) || !is_object($config) || !method_exists($config, 'set')) {
            return;
        }

        try {
            $pipeline = $config->get('cms.auth.pipeline', []);
            $pipeline = is_array($pipeline) ? $pipeline : [];

            if ($pipeline !== [] && array_is_list($pipeline)) {
                $pipeline = ['*' => $pipeline];
            }

            $any = array_values((array) ($pipeline['*'] ?? []));

            if (in_array(self::class, $any, true)) {
                return;
            }

            array_unshift($any, self::class);
            $pipeline['*'] = $any;
            $config->set('cms.auth.pipeline', $pipeline);
        } catch (\Throwable) {
            // Without the pipe there are no login signals; logins work as before.
        }
    }

    /**
     * @param object $attempt EvolutionCMS\Auth\LoginAttempt
     * @return mixed what the rest of the chain returned
     */
    public function handle($attempt, \Closure $next)
    {
        // Refused before the credentials are checked, and not noted as a failed login.
        self::guard($attempt);

        try {
            $user = $next($attempt);
        } catch (\Throwable $e) {
            if (!self::pendingSecondFactor($e)) {
                self::note($attempt, false);
            }

            throw $e;
        }

        self::note($attempt, $user !== null && $user !== false);

        return $user;
    }

    /**
     * The local responder on logins (outside observe mode): a blocked IP is refused, a
     * challenged one must pass {@see Challenge}. Remember-me logins are left alone.
     */
    private static function guard(mixed $attempt): void
    {
        $refusal = null;

        try {
            $stage = is_object($attempt) && is_string($attempt->stage ?? null) ? $attempt->stage : '';
            $request = self::request();

            if (!Config::isEnabled() || in_array($stage, self::SKIPPED_STAGES, true)) {
                return;
            }

            $ip = Ip::client($request);
            $decision = Guard::decide($ip);

            if ($decision === null) {
                return;
            }

            if ($decision['state'] === Policy::BLOCK) {
                $refusal = Lang::get('login_refused', ['minutes' => (int) ceil($decision['retry'] / 60)]);
            } elseif ($decision['state'] === Policy::CHALLENGE && Config::securityResponder('challenge')) {
                $input = $request !== null ? $request->request->all() + $request->query->all() : $_POST;

                if (!Challenge::passed(Challenge::method(), (string) $ip, $input)) {
                    $refusal = Lang::get('login_challenge');
                }
            }
        } catch (\Throwable) {
            return;
        }

        if ($refusal !== null) {
            throw self::refusal($refusal);
        }
    }

    /** The core's ServiceActionException when it exists (the login form shows its message). */
    private static function refusal(string $message): \Throwable
    {
        $class = 'EvolutionCMS\\Exceptions\\ServiceActionException';

        return class_exists($class) ? new $class($message) : new \RuntimeException($message);
    }

    /** sha256 of the trimmed, lower-cased username, 16 hex characters; '' for none. */
    public static function userHash(mixed $username): string
    {
        $username = is_scalar($username) ? mb_strtolower(trim((string) $username)) : '';

        return $username === '' ? '' : substr(hash('sha256', 'aa-login|' . $username), 0, 16);
    }

    private static function note(mixed $attempt, bool $ok): void
    {
        try {
            $stage = is_object($attempt) && is_string($attempt->stage ?? null) ? $attempt->stage : '';

            if (!Config::isEnabled() || in_array($stage, self::SKIPPED_STAGES, true)) {
                return;
            }

            $data = is_object($attempt) && is_array($attempt->data ?? null) ? $attempt->data : [];
            $request = self::request();
            $record = Signals::signalRecord($ok ? self::OK : self::FAILED, [
                'severity' => $ok ? 0 : 1,
                'method' => $request !== null ? $request->getRealMethod() : '',
                'path' => $request !== null ? $request->getPathInfo() : '',
                'ua' => $request !== null ? (string) $request->headers->get('User-Agent', '') : '',
                'detail' => array_filter(['stage' => substr($stage, 0, 16), 'uh' => self::userHash($data['username'] ?? '')], static fn ($v) => $v !== ''),
            ], SiteKey::current(), self::ORIGIN);

            if ($record !== null) {
                Buffer::add($record);
                Events::flushInConsole();
            }
        } catch (\Throwable) {
            // A login is never stopped or changed by analytics.
        }
    }

    /** The core's TwoFactor::PENDING code on a ServiceActionException: the login is not over yet. */
    private static function pendingSecondFactor(\Throwable $e): bool
    {
        $constant = 'EvolutionCMS\\Auth\\TwoFactor::PENDING';

        return is_a($e, 'EvolutionCMS\\Exceptions\\ServiceActionException') && defined($constant) && $e->getCode() === constant($constant);
    }

    private static function request(): ?\Illuminate\Http\Request
    {
        try {
            $request = function_exists('app') && app()->bound('request') ? app('request') : null;

            return $request instanceof \Illuminate\Http\Request ? $request : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
