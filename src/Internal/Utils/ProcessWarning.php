<?php

declare(strict_types=1);

namespace Shopify\App\Internal\Utils;

use Throwable;

/**
 * Emits advisory warnings via error_log() at most once per process (or once per
 * server/worker pool on request-resetting SAPIs such as PHP-FPM) without ever
 * throwing or disrupting application code.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ProcessWarning
{
    /** Maximum number of active server/pool entries retained in the cross-request state file. */
    private const MAX_STATE_ENTRIES = 64;

    private const STATE_FILE_NAME = 'warnings.state';

    /** @var array<string, bool> */
    private static array $warned = [];

    /**
     * Emit $message via error_log() once per process (or once per server/worker pool
     * on request-resetting SAPIs) for the given $namespace and $dedupeKey.
     *
     * Any Throwable from disabled functions, filesystem restrictions, or strict
     * userland error handlers is caught so an advisory warning never fails callers.
     */
    public static function emitOnce(string $namespace, string $dedupeKey, string $message): void
    {
        $inProcessKey = $namespace . "\0" . $dedupeKey;
        if (!empty(self::$warned[$inProcessKey])) {
            return;
        }

        self::$warned[$inProcessKey] = true;

        $handlerSet = false;
        try {
            if (!function_exists('error_log')) {
                return;
            }

            // Suppress filesystem/proc/logging warnings even under strict userland error handlers
            // (such as Laravel/Symfony/PHPUnit) so read-only containers or open_basedir never throw.
            if (function_exists('set_error_handler') && function_exists('restore_error_handler')) {
                set_error_handler(static fn (): bool => true);
                $handlerSet = true;
            }

            $sapi = function_exists('php_sapi_name') ? php_sapi_name() : PHP_SAPI;
            if (!is_string($sapi) || $sapi === '') {
                $sapi = PHP_SAPI;
            }

            if (
                self::isRequestResettingSapi($sapi)
                && !self::claimCrossRequestSlot($sapi, $namespace, $dedupeKey)
            ) {
                return;
            }

            error_log($message);
        } catch (Throwable) {
            // Emitting an advisory warning must never break application code.
        } finally {
            if ($handlerSet) {
                try {
                    restore_error_handler();
                } catch (Throwable) {
                    // Nothing left to recover; never break callers.
                }
            }
        }
    }

    private static function isRequestResettingSapi(string $sapi): bool
    {
        return $sapi !== 'cli' && $sapi !== 'phpdbg';
    }

    /**
     * Claims the single cross-request warning slot for the running server or worker pool
     * and warning key.
     *
     * Returns true only when this request positively persisted a new claim (in APCu or in
     * a verified UID-private state file). Returns false when another request already warned
     * or when no safe cross-request store is available, avoiding per-request log flooding.
     */
    private static function claimCrossRequestSlot(
        string $sapi,
        string $namespace,
        string $dedupeKey
    ): bool {
        $scope = self::resolveCrossRequestProcess($sapi);
        $scopeId = $scope !== null
            ? $scope['role'] . ':' . $scope['pid'] . "\0" . self::readProcessStartTime($scope['pid'])
            : "no-pid\0";
        $fingerprint = hash(
            'sha256',
            $sapi . "\0" . $scopeId . "\0" . $namespace . "\0" . $dedupeKey
        );

        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_add')) {
            $apcuKey = 'shopify_app_warning:' . $namespace . ':' . $fingerprint;
            if (apcu_add($apcuKey, true)) {
                return true;
            }
            if (function_exists('apcu_exists') && apcu_exists($apcuKey)) {
                return false;
            }
        }

        if ($scope === null) {
            return false;
        }

        return self::claimStateFileEntry($scope['pid'] . ':' . $fingerprint);
    }

    /**
     * Multi-worker pool SAPIs (PHP-FPM, Apache mod_php, LiteSpeed, FastCGI) recycle worker
     * PIDs under a shared master process, so scope to the parent PID when available. Single-process
     * request-resetting SAPIs (such as php -S) scope to their own PID.
     *
     * Returns null when neither process identifier is available (for example, when getmypid
     * is disabled via disable_functions).
     *
     * @return array{pid: int, role: string}|null
     */
    private static function resolveCrossRequestProcess(string $sapi): ?array
    {
        $poolSapis = ['fpm-fcgi', 'apache2handler', 'litespeed', 'cgi-fcgi'];
        if (in_array($sapi, $poolSapis, true) && function_exists('posix_getppid')) {
            $ppid = posix_getppid();
            if ($ppid > 0) {
                return ['pid' => $ppid, 'role' => 'ppid'];
            }
        }

        if (function_exists('getmypid')) {
            $pid = getmypid();
            if (is_int($pid) && $pid > 0) {
                return ['pid' => $pid, 'role' => 'pid'];
            }
        }

        return null;
    }

    private static function readProcessStartTime(int $pid): string
    {
        if ($pid <= 0 || !function_exists('file_get_contents')) {
            return '';
        }

        $stat = file_get_contents('/proc/' . $pid . '/stat');
        if (!is_string($stat)) {
            return '';
        }

        $closeParen = strrpos($stat, ')');
        if ($closeParen === false) {
            return '';
        }

        // In /proc/<pid>/stat, field 22 (starttime) is index 19 after ") ".
        $fields = explode(' ', substr($stat, $closeParen + 2));
        return isset($fields[19]) && preg_match('/^\d+$/', $fields[19]) === 1 ? $fields[19] : '';
    }

    /**
     * Returns true only when this call newly persisted $entry to the state file;
     * returns false when $entry was already recorded or persistence failed.
     */
    private static function claimStateFileEntry(string $entry): bool
    {
        $stateTarget = self::resolvePrivateTempDir();
        if ($stateTarget === null) {
            return false;
        }

        $path = $stateTarget['dir'] . DIRECTORY_SEPARATOR . self::STATE_FILE_NAME;
        $uid = $stateTarget['uid'];
        $needle = "\n" . $entry . "\n";

        // Fast path: check existing state without taking an exclusive lock.
        $fileStat = lstat($path);
        if (is_array($fileStat)) {
            // Require a regular file (S_IFREG = 0100000) owned by the current effective UID.
            if (($fileStat['mode'] & 0170000) !== 0100000 || $fileStat['uid'] !== $uid) {
                return false;
            }
            if (function_exists('file_get_contents')) {
                $contents = file_get_contents($path, false, null, 0, 8192);
                if (is_string($contents) && str_contains("\n" . $contents, $needle)) {
                    return false;
                }
            }
        }

        $fp = fopen($path, 'c+');
        if ($fp === false) {
            return false;
        }

        try {
            $fdStat = fstat($fp);
            if (
                !is_array($fdStat)
                || ($fdStat['mode'] & 0170000) !== 0100000
                || $fdStat['uid'] !== $uid
            ) {
                return false;
            }

            if (!flock($fp, LOCK_EX)) {
                return false;
            }

            try {
                rewind($fp);
                $contents = stream_get_contents($fp, 8192);
                $lines = is_string($contents) && $contents !== ''
                    ? explode("\n", trim($contents))
                    : [];

                if (in_array($entry, $lines, true)) {
                    return false;
                }

                $kept = self::pruneStateEntries($lines);
                $kept[] = $entry;
                if (count($kept) > self::MAX_STATE_ENTRIES) {
                    $kept = array_slice($kept, -self::MAX_STATE_ENTRIES);
                }

                $payload = implode("\n", $kept) . "\n";
                if (
                    !rewind($fp)
                    || !ftruncate($fp, 0)
                    || fwrite($fp, $payload) !== strlen($payload)
                    || !fflush($fp)
                ) {
                    return false;
                }

                return true;
            } finally {
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }

    /**
     * Resolves a per-UID 0700 directory inside sys_get_temp_dir(), refusing to use
     * the shared temp directory whenever ownership and permissions cannot be verified.
     *
     * @return array{dir: string, uid: int}|null
     */
    private static function resolvePrivateTempDir(): ?array
    {
        if (!function_exists('posix_geteuid')) {
            return null;
        }

        $tmpRoot = sys_get_temp_dir();
        if (!is_string($tmpRoot) || $tmpRoot === '') {
            return null;
        }

        $uid = posix_geteuid();
        $dir = rtrim($tmpRoot, '/\\')
            . DIRECTORY_SEPARATOR
            . 'shopify-app-php-'
            . substr(hash('sha256', 'uid-' . $uid), 0, 16);

        $stat = lstat($dir);
        if ($stat === false) {
            mkdir($dir, 0700);
            clearstatcache(true, $dir);
            $stat = lstat($dir);
        }

        if (!is_array($stat)) {
            return null;
        }

        // Reject symlinks or non-directories (S_IFDIR = 0040000).
        if (($stat['mode'] & 0170000) !== 0040000) {
            return null;
        }

        // Require ownership by the current effective UID and no group/other access.
        if ($stat['uid'] !== $uid || ($stat['mode'] & 0077) !== 0) {
            return null;
        }

        return ['dir' => $dir, 'uid' => $uid];
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function pruneStateEntries(array $lines): array
    {
        $canCheckPid = function_exists('posix_kill') && function_exists('posix_get_last_error');
        $kept = [];

        foreach ($lines as $line) {
            if (!preg_match('/^(\d+):[0-9a-f]{64}$/', $line, $matches)) {
                continue;
            }

            $pid = (int) $matches[1];
            // ESRCH (3): process no longer exists; EPERM (1) means it is still running under another UID.
            if ($pid > 0 && $canCheckPid && !posix_kill($pid, 0) && posix_get_last_error() === 3) {
                continue;
            }

            $kept[] = $line;
        }

        return $kept;
    }
}
