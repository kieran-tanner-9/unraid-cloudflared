<?php
namespace Cloudflared;

$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
require_once "$docroot/plugins/cloudflared/include/Security.php";

// Must run before any plugin class is loaded or any action is taken
Security::requirePostWithCsrf(true);

header('Content-Type: application/json');

require_once "$docroot/plugins/cloudflared/include/ServiceManager.php";
require_once "$docroot/plugins/cloudflared/include/Config.php";
require_once "$docroot/plugins/cloudflared/include/Logger.php";

try {
    $action = $_POST['action'] ?? '';
    $serviceManager = new ServiceManager();

    switch ($action) {
        case 'apply':
            if (!isset($_POST['config']) || !is_array($_POST['config'])) {
                throw new \Exception('Invalid configuration data');
            }
            $result = $serviceManager->applyConfig($_POST['config']);
            echo json_encode($result);
            break;

        case 'start':
            echo json_encode($serviceManager->start());
            break;

        case 'stop':
            echo json_encode($serviceManager->stop());
            break;

        case 'restart':
            echo json_encode($serviceManager->restart());
            break;

        case 'status':
            echo json_encode([
                'success' => true,
                'running' => $serviceManager->isRunning(),
                'update' => $serviceManager->getUpdateStatus(),
            ]);
            break;

        case 'check_update':
            echo json_encode($serviceManager->checkForUpdate());
            break;

        case 'run_update':
            echo json_encode($serviceManager->runUpdate());
            break;

        default:
            throw new \Exception('Invalid action specified');
    }
} catch (\Exception $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
