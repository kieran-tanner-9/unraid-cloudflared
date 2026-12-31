<?php
namespace Cloudflared;

$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
require_once "$docroot/plugins/cloudflared/include/Security.php";

// Must run before the logger is loaded or the log file is touched
Security::requirePostWithCsrf(false);

require_once "$docroot/plugins/cloudflared/include/Logger.php";

try {
    $logger = Logger::getInstance();
    $logger->clear();
    echo "Logs cleared successfully";
} catch (\Exception $e) {
    http_response_code(500);
    echo "Error clearing logs: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
