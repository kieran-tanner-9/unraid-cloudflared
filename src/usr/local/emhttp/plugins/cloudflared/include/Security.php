<?php
namespace Cloudflared;

/**
 * Request guards for plugin AJAX endpoints.
 *
 * Unraid already validates csrf_token globally for POST requests, but the
 * plugin checks it explicitly against /var/local/emhttp/var.ini as defence in
 * depth so it never relies on global webGUI middleware alone.
 */
class Security {
    private const VAR_INI = '/var/local/emhttp/var.ini';

    public static function requirePostWithCsrf($json = true) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::deny(405, 'Method not allowed', $json, ['Allow: POST']);
        }

        $sent = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        $expected = self::getExpectedToken();

        // Fail closed: if the server token cannot be read, refuse the request.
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

        // INI_SCANNER_RAW prevents PHP from choking on special characters elsewhere in var.ini
        $var = @parse_ini_file(self::VAR_INI, false, INI_SCANNER_RAW);
        if (is_array($var) && isset($var['csrf_token'])) {
            return trim((string)$var['csrf_token'], "\"' \t\r\n");
        }

        // Fallback regex in case an unrelated line in var.ini has non-standard INI syntax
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
