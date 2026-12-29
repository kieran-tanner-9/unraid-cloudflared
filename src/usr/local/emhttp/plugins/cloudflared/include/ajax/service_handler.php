<?php
namespace Cloudflared;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

header('Content-Type: application/json');

$docroot = $docroot ?? $_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp';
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
