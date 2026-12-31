<?php
namespace Cloudflared;

$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
require_once "$docroot/plugins/cloudflared/include/Security.php";

Security::requireGetOnly();

require_once "$docroot/plugins/cloudflared/include/Config.php";
require_once "$docroot/plugins/cloudflared/include/Logger.php";

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

try {
    $logger = Logger::getInstance();
    echo $logger->getFormattedLogs();
} catch (\Exception $e) {
    http_response_code(500);
    echo "<div class='log-line log-line-error'>Error fetching logs: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
}
