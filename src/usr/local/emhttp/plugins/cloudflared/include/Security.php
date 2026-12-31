<?php
namespace Cloudflared;

/**
 * Request guards for plugin AJAX endpoints.
 *
 * On Unraid, PHP's auto_prepend_file (/usr/local/emhttp/webGui/include/local_prepend.php)
 * validates csrf_token with hash_equals() on every POST request and then unsets
 * $_POST['csrf_token'] and $_SERVER['HTTP_X_CSRF_TOKEN'] before plugin code runs.
 *
 * This guard:
 *  1. Strictly enforces POST (closing the gap where local_prepend.php skips non-POST).
 *  2. Confirms Unraid's local_prepend.php actually executed its POST CSRF check.
 *  3. If local_prepend.php was not loaded, falls back to validating csrf_token directly
 *     against /var/local/emhttp/var.ini (failing closed with HTTP 403).
 */
class Security {
    private const VAR_INI = '/var/local/emhttp/var.ini';

    public static function requirePostWithCsrf($json = true) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::deny(405, 'Method not allowed', $json, ['Allow: POST']);
        }

        // On Unraid, local_prepend.php defines csrf_terminate(), loads $var['csrf_token'],
        // verifies the submitted token with hash_equals() (exiting 403 on failure),
        // and then unsets $_POST['csrf_token'] / $_SERVER['HTTP_X_CSRF_TOKEN'].
        if (function_exists('csrf_terminate') && !empty($GLOBALS['var']['csrf_token'])) {
            return;
        }

        // Fallback if invoked outside Unraid's auto_prepend_file: validate directly and fail closed.
        $sent = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        $expected = self::getExpectedToken();

        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            self::deny(403, 'Invalid or missing security token. Please refresh the page and try again.', $json);
        }
    }

    public static function requireGetOnly() {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            self::deny(405, 'Method not allowed', false, ['Allow: GET, HEAD']);
        }
    }

    private static function getExpectedToken() {
        if (!is_readable(self::VAR_INI)) {
            return '';
        }

        $var = @parse_ini_file(self::VAR_INI, false, INI_SCANNER_RAW);
        if (is_array($var) && isset($var['csrf_token'])) {
            return trim((string)$var['csrf_token'], "\"' \t\r\n");
        }

        $raw = @file_get_contents(self::VAR_INI);
        if ($raw !== false && preg_match('/^\s*csrf_token\s*=\s*"?([^"\r\n]+)"?/m', $raw, $m)) {
            return trim($m[1]);
        }

        return '';
    }

    private static function deny($code, $message, $json, array $headers = []) {
        http_response_code($code);
        foreach ($headers as $header) {
            header($header);
        }
        if ($json) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $message]);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit;
    }
}
