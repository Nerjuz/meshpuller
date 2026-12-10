<?php

require_once __DIR__ . '/config.php';

// Dinamiškai nustatome šakninį katalogą (tiek www/admin, tiek www/public/admin atveju)
$possibleSrc = [
    __DIR__ . '/../src',
    __DIR__ . '/../../src',
];
$possibleVendor = [
    __DIR__ . '/../vendor',
    __DIR__ . '/../../vendor',
];

$srcDir = null;
foreach ($possibleSrc as $dir) {
    if (file_exists($dir . '/MeshCoreDecoder.php')) {
        $srcDir = $dir;
        break;
    }
}

$vendorDir = null;
foreach ($possibleVendor as $dir) {
    if (file_exists($dir . '/autoload.php')) {
        $vendorDir = $dir;
        break;
    }
}
if ($srcDir && file_exists($srcDir . '/autoload.php')) {
    require_once $srcDir . '/autoload.php';
}
if ($vendorDir) {
    require_once $vendorDir . '/autoload.php';
} elseif ($srcDir) {
    require_once $srcDir . '/MeshCoreDecoder.php';
    require_once $srcDir . '/RawPacketRepository.php';
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Nepavyko rasti MeshCore klasių katalogo']);
    exit;
}

use MeshCore\MeshCoreDecoder;
use MeshCore\RawPacketRepository;

header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// -----------------------------------------------------------------------------
// 1. Vieši veiksmai (Prisijungimas / Būsenos patikra)
// -----------------------------------------------------------------------------
if ($action === 'check_auth') {
    echo json_encode([
        'success'       => true,
        'authenticated' => isAdminLoggedIn(),
        'login_time'    => $_SESSION['meshcore_admin_login_time'] ?? null
    ]);
    exit;
}

if ($action === 'login') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $password = trim($data['password'] ?? '');

    if (empty($password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Įveskite administratoriaus slaptažodį']);
        exit;
    }

    if (adminLogin($password)) {
        echo json_encode([
            'success' => true,
            'message' => 'Sėkmingai prisijungta prie administravimo pulto'
        ]);
    } else {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error'   => 'Neteisingas administratoriaus slaptažodis!'
        ]);
    }
    exit;
}

if ($action === 'logout') {
    adminLogout();
    echo json_encode(['success' => true, 'message' => 'Atsijungta']);
    exit;
}

// -----------------------------------------------------------------------------
// 2. Visi tolesni veiksmai reikalauja aktyvios administratoriaus sesijos
// -----------------------------------------------------------------------------
requireAdminAuthJson();
// Iškart atrakiname PHP sesijos failą, kad lygiagrečios naršyklės užklausos (telemetry, bots, stats) neblokuotų viena kitos!
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$repository = null;
$decoder = new MeshCoreDecoder();

try {
    $repository = new RawPacketRepository();
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Nepavyko prisijungti prie duomenų bazės: ' . $e->getMessage()
    ]);
    exit;
}

// Duomenų bazės / sistemos statistika
if ($action === 'stats') {
    try {
        $repository->cleanupInvalidTelemetry();
        $repository->cleanupInvalidSignatureNodes(false);
        $nodeStats = $repository->getNodeStats();
        $rawStats  = $repository->getStats();
        $telStats  = $repository->getTelemetryStats();
        $botsList  = $repository->getAllBots();

        echo json_encode([
            'success'   => true,
            'nodes'     => $nodeStats,
            'raw'       => $rawStats,
            'telemetry' => $telStats,
            'bots'      => [
                'total_bots'    => count($botsList),
                'active_bots'   => count(array_filter($botsList, fn($b) => !empty($b['enabled']))),
                'disabled_bots' => count(array_filter($botsList, fn($b) => empty($b['enabled']))),
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// ⚙️ Sistemos ir geolokacijos nustatymų valdymas
// -----------------------------------------------------------------------------
if ($action === 'settings') {
    try {
        $geoStats = $repository->getGeolocationFilterStats();
        echo json_encode([
            'success'  => true,
            'settings' => $geoStats['settings'],
            'stats'    => [
                'total_nodes'      => $geoStats['total_nodes'],
                'nodes_in_lt'      => $geoStats['nodes_in_lt'],
                'nodes_outside_lt' => $geoStats['nodes_outside_lt'],
                'nodes_no_coords'  => $geoStats['nodes_no_coords']
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'save_settings') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    try {
        $rawInput = file_get_contents('php://input');
        $data = json_decode($rawInput, true) ?: $_POST;

        $newSettings = [];
        if (isset($data['enable_source_routing'])) {
            $newSettings['enable_source_routing'] = ($data['enable_source_routing'] === true || $data['enable_source_routing'] === '1' || $data['enable_source_routing'] === 1);
        }
        if (isset($data['filter_lithuania_enabled'])) {
            $newSettings['filter_lithuania_enabled'] = ($data['filter_lithuania_enabled'] === true || $data['filter_lithuania_enabled'] === '1' || $data['filter_lithuania_enabled'] === 1);
        }
        if (isset($data['filter_lithuania_include_no_coords'])) {
            $newSettings['filter_lithuania_include_no_coords'] = ($data['filter_lithuania_include_no_coords'] === true || $data['filter_lithuania_include_no_coords'] === '1' || $data['filter_lithuania_include_no_coords'] === 1);
        }
        if (isset($data['lithuania_lat_min']) && is_numeric($data['lithuania_lat_min'])) {
            $newSettings['lithuania_lat_min'] = (float)$data['lithuania_lat_min'];
        }
        if (isset($data['lithuania_lat_max']) && is_numeric($data['lithuania_lat_max'])) {
            $newSettings['lithuania_lat_max'] = (float)$data['lithuania_lat_max'];
        }
        if (isset($data['lithuania_lon_min']) && is_numeric($data['lithuania_lon_min'])) {
            $newSettings['lithuania_lon_min'] = (float)$data['lithuania_lon_min'];
        }
        if (isset($data['lithuania_lon_max']) && is_numeric($data['lithuania_lon_max'])) {
            $newSettings['lithuania_lon_max'] = (float)$data['lithuania_lon_max'];
        }
        if (isset($data['max_telemetry_fails']) && is_numeric($data['max_telemetry_fails'])) {
            $newSettings['max_telemetry_fails'] = max(0, (int)$data['max_telemetry_fails']);
        }
        if (isset($data['path_reset_fail_threshold']) && is_numeric($data['path_reset_fail_threshold'])) {
            $newSettings['path_reset_fail_threshold'] = max(0, (int)$data['path_reset_fail_threshold']);
        }
        if (isset($data['min_telemetry_interval_mins']) && is_numeric($data['min_telemetry_interval_mins'])) {
            $newSettings['min_telemetry_interval_mins'] = max(0, (int)$data['min_telemetry_interval_mins']);
        }
        if (isset($data['min_retry_interval_mins']) && is_numeric($data['min_retry_interval_mins'])) {
            $newSettings['min_retry_interval_mins'] = max(1, (int)$data['min_retry_interval_mins']);
        }
        if (isset($data['telemetry_chart_days']) && is_numeric($data['telemetry_chart_days'])) {
            $newSettings['telemetry_chart_days'] = max(1, min(365, (int)$data['telemetry_chart_days']));
        }
        if (isset($data['max_telemetry_age_days']) && is_numeric($data['max_telemetry_age_days'])) {
            $newSettings['max_telemetry_age_days'] = max(0, (int)$data['max_telemetry_age_days']);
        }
        if (isset($data['api_cache_ttl_mins']) && is_numeric($data['api_cache_ttl_mins'])) {
            $newSettings['api_cache_ttl_mins'] = max(0, min(1440, (int)$data['api_cache_ttl_mins']));
        }
        if (isset($data['api_node_telemetry_limit']) && is_numeric($data['api_node_telemetry_limit'])) {
            $val = max(1, min(5000, (int)$data['api_node_telemetry_limit']));
            $newSettings['api_node_telemetry_limit'] = $val;
            $newSettings['api_node_telemetry_days'] = $val;
        } elseif (isset($data['api_node_telemetry_days']) && is_numeric($data['api_node_telemetry_days'])) {
            $val = max(1, min(5000, (int)$data['api_node_telemetry_days']));
            $newSettings['api_node_telemetry_limit'] = $val;
            $newSettings['api_node_telemetry_days'] = $val;
        }
        if (isset($data['auto_add_new_repeaters'])) {
            $newSettings['auto_add_new_repeaters'] = ($data['auto_add_new_repeaters'] === true || $data['auto_add_new_repeaters'] === '1' || $data['auto_add_new_repeaters'] === 1);
        }

        $saved = $repository->saveSettings($newSettings);
        try {
            (new \MeshCore\Services\ApiCacheService())->clear();
        } catch (\Throwable $e) {}
        $geoStats = $repository->getGeolocationFilterStats();

        echo json_encode([
            'success'  => true,
            'message'  => 'Nustatymai sėkmingai išsaugoti!',
            'settings' => $saved,
            'stats'    => [
                'total_nodes'      => $geoStats['total_nodes'],
                'nodes_in_lt'      => $geoStats['nodes_in_lt'],
                'nodes_outside_lt' => $geoStats['nodes_outside_lt'],
                'nodes_no_coords'  => $geoStats['nodes_no_coords']
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Išvalyti API atsakymų kešą
if ($action === 'clear_api_cache') {
    try {
        $cacheService = new \MeshCore\Services\ApiCacheService();
        $cleared = $cacheService->clear();
        echo json_encode([
            'success' => true,
            'message' => "API kešas sėkmingai išvalytas (pašalinta failų: {$cleared}).",
            'cleared' => $cleared
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Mazgų sąrašas su filtrais
if ($action === 'nodes') {
    $filters = [
        'search'      => $_GET['search'] ?? null,
        'type'        => $_GET['type'] ?? null,
        'update'      => isset($_GET['update']) && $_GET['update'] !== '' ? $_GET['update'] : null,
        'status'      => $_GET['status'] ?? null,
        'is_disabled' => isset($_GET['is_disabled']) && $_GET['is_disabled'] !== '' ? $_GET['is_disabled'] : null,
        'bot_id'      => $_GET['bot_id'] ?? null,
    ];
    $limit   = max(1, min(500, (int)($_GET['limit'] ?? 50)));
    $offset  = max(0, (int)($_GET['offset'] ?? 0));
    $sortBy  = $_GET['sort_by'] ?? null;
    $sortDir = $_GET['sort_dir'] ?? 'desc';

    try {
        $result = $repository->getFilteredNodes($filters, $limit, $offset, $sortBy, $sortDir);
        echo json_encode(array_merge(['success' => true], $result), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Mazgo nustatymų atnaujinimas
if ($action === 'update_node') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $publicKeyOrNodeId = trim($data['public_key'] ?? $data['node_id'] ?? '');
    if (empty($publicKeyOrNodeId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas mazgo identifikatorius (public_key arba node_id)']);
        exit;
    }

    $fieldsToUpdate = [];
    if (array_key_exists('node_name', $data)) {
        $fieldsToUpdate['node_name'] = $data['node_name'];
    }
    if (array_key_exists('password', $data)) {
        $fieldsToUpdate['password'] = $data['password'];
    }
    if (array_key_exists('update', $data)) {
        $fieldsToUpdate['update'] = (bool)$data['update'];
    }
    if (array_key_exists('is_disabled', $data)) {
        $fieldsToUpdate['is_disabled'] = (bool)$data['is_disabled'];
    }
    if (array_key_exists('is_repeater', $data)) {
        $fieldsToUpdate['is_repeater'] = (bool)$data['is_repeater'];
    }
    if (array_key_exists('latitude', $data)) {
        $fieldsToUpdate['latitude'] = $data['latitude'];
    }
    if (array_key_exists('longitude', $data)) {
        $fieldsToUpdate['longitude'] = $data['longitude'];
    }
    if (array_key_exists('telemetry_fail_count', $data)) {
        $fieldsToUpdate['telemetry_fail_count'] = max(0, (int)$data['telemetry_fail_count']);
    }
    if (array_key_exists('last_path', $data)) {
        $fieldsToUpdate['last_path'] = $data['last_path'];
    }
    if (array_key_exists('bot_id', $data)) {
        $fieldsToUpdate['bot_id'] = $data['bot_id'];
    }
    if (array_key_exists('is_bot_locked', $data)) {
        $fieldsToUpdate['is_bot_locked'] = !empty($data['is_bot_locked']) ? 1 : 0;
    }

    try {
        $updated = $repository->updateNodeDetails($publicKeyOrNodeId, $fieldsToUpdate);
        if ($updated) {
            echo json_encode([
                'success' => true,
                'message' => 'Mazgo nustatymai sėkmingai išsaugoti!'
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'error'   => 'Mazgas nerastas arba duomenys nepasikeitė'
            ]);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Mazgo pašalinimas
if ($action === 'delete_node') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $publicKeyOrNodeId = trim((string)($data['public_key'] ?? $data['node_id'] ?? ''));

    if (empty($publicKeyOrNodeId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas mazgo identifikatorius (public_key arba node_id)']);
        exit;
    }

    try {
        $deleted = $repository->deleteNode($publicKeyOrNodeId);
        echo json_encode([
            'success' => $deleted,
            'message' => $deleted ? 'Mazgas sėkmingai pašalintas!' : 'Nepavyko pašalinti mazgo'
        ]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🤖 BOTŲ VALDYMAS (ESP32 Gateway Botai)
// -----------------------------------------------------------------------------

// Botų sąrašas su priskirtų mazgų statistika
if ($action === 'bots') {
    try {
        $bots = $repository->getBotsWithNodeCounts();
        echo json_encode([
            'success' => true,
            'count'   => count($bots),
            'bots'    => $bots
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Boto išsaugojimas (sukūrimas arba redagavimas)
if ($action === 'save_bot') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $botId = strtoupper(substr(trim((string)($data['bot_id'] ?? '')), 0, 32));
    if (empty($botId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Privaloma nurodyti Boto ID (pvz. KLP, VILNIUS)']);
        exit;
    }

    $isNew = !empty($data['is_new']) || empty($data['original_bot_id']);
    $originalBotId = !empty($data['original_bot_id']) 
        ? strtoupper(substr(trim((string)$data['original_bot_id']), 0, 32)) 
        : $botId;

    try {
        $existing = $repository->getBotById($originalBotId);

        if ($isNew && $existing) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => "Botas su identifikatoriumi '{$botId}' jau egzistuoja!"]);
            exit;
        }

        if (!$isNew && $existing) {
            // Atnaujinimas (Update)
            $updateData = [
                'name'                    => $data['name'] ?? null,
                'public_key'              => $data['public_key'] ?? null,
                'enabled'                 => isset($data['enabled']) ? (bool)$data['enabled'] : true,
                'latitude'                => $data['latitude'] ?? null,
                'longitude'               => $data['longitude'] ?? null,
                'telemetry_interval_mins' => $data['telemetry_interval_mins'] ?? null,
                'retry_interval_mins'     => $data['retry_interval_mins'] ?? null,
                'active_hour_start'       => $data['active_hour_start'] ?? null,
                'active_hour_end'         => $data['active_hour_end'] ?? null,
                'description'             => $data['description'] ?? null,
            ];
            if ($botId !== $originalBotId) {
                $updateData['new_bot_id'] = $botId;
            }

            $ok = $repository->updateBot($originalBotId, $updateData);
            if ($ok) {
                echo json_encode([
                    'success' => true,
                    'message' => "Boto '{$botId}' duomenys sėkmingai atnaujinti!"
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error'   => 'Nepavyko atnaujinti boto duomenų arba duomenys nepasikeitė'
                ]);
            }
        } else {
            // Sukūrimas (Create)
            $createData = [
                'bot_id'                  => $botId,
                'name'                    => !empty($data['name']) ? $data['name'] : "Botas {$botId}",
                'public_key'              => $data['public_key'] ?? null,
                'enabled'                 => isset($data['enabled']) ? (bool)$data['enabled'] : true,
                'latitude'                => $data['latitude'] ?? null,
                'longitude'               => $data['longitude'] ?? null,
                'telemetry_interval_mins' => $data['telemetry_interval_mins'] ?? null,
                'retry_interval_mins'     => $data['retry_interval_mins'] ?? null,
                'active_hour_start'       => $data['active_hour_start'] ?? null,
                'active_hour_end'         => $data['active_hour_end'] ?? null,
                'description'             => $data['description'] ?? null,
            ];

            $ok = $repository->createBot($createData);
            if ($ok) {
                echo json_encode([
                    'success' => true,
                    'message' => "Naujas botas '{$botId}' sėkmingai sukurtas!"
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error'   => 'Nepavyko sukurti naujo boto'
                ]);
            }
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Boto įjungimas / išjungimas (Toggle)
if ($action === 'toggle_bot') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $botId = strtoupper(substr(trim((string)($data['bot_id'] ?? '')), 0, 32));

    if (empty($botId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas Boto ID']);
        exit;
    }

    try {
        $bot = $repository->getBotById($botId);
        if (!$bot) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => "Botas '{$botId}' nerastas"]);
            exit;
        }

        $newEnabled = empty($bot['enabled']);
        $repository->updateBot($botId, ['enabled' => $newEnabled]);
        echo json_encode([
            'success' => true,
            'enabled' => $newEnabled,
            'message' => "Boto '{$botId}' būsena pakeista į: " . ($newEnabled ? 'Aktyvus' : 'Išjungtas')
        ]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Boto trynimas
if ($action === 'delete_bot') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $botId = strtoupper(substr(trim((string)($data['bot_id'] ?? '')), 0, 32));

    if (empty($botId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas Boto ID']);
        exit;
    }

    try {
        $deleted = $repository->deleteBot($botId);
        if ($deleted) {
            echo json_encode([
                'success' => true,
                'message' => "Botas '{$botId}' sėkmingai pašalintas"
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'error'   => "Nepavyko pašalinti boto '{$botId}'"
            ]);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Kartotuvų (R) priskyrimas botui pagal atstumo spindulį (km), neliečiant užrakintų (is_bot_locked)
if ($action === 'assign_bot_repeaters_by_distance') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $botId = strtoupper(substr(trim((string)($data['bot_id'] ?? '')), 0, 32));
    $radiusKm = isset($data['radius_km']) && is_numeric($data['radius_km']) ? (float)$data['radius_km'] : 0.0;
    $lat = (isset($data['latitude']) && $data['latitude'] !== '' && is_numeric($data['latitude'])) ? (float)$data['latitude'] : null;
    $lon = (isset($data['longitude']) && $data['longitude'] !== '' && is_numeric($data['longitude'])) ? (float)$data['longitude'] : null;
    $dryRun = !empty($data['dry_run']);

    if ($botId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas boto identifikatorius (bot_id)']);
        exit;
    }
    if ($radiusKm <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Įveskite teigiamą atstumo spindulį (km)']);
        exit;
    }

    try {
        $res = $repository->assignRepeatersByDistance($botId, $radiusKm, $lat, $lon, $dryRun);
        $msg = $dryRun
            ? "Spindulyje {$res['radius_km']} km rasta {$res['matched_total']} kartotuvų: bus priskirta {$res['assigned_count']}, jau priskirta {$res['already_assigned_count']}, užrakinta (praleista) {$res['locked_skipped_count']}."
            : "Botui '{$botId}' ({$res['radius_km']} km spinduliu) sėkmingai priskirta {$res['assigned_count']} kartotuvų (jau priskirta: {$res['already_assigned_count']}, užrakinta ir nekeista: {$res['locked_skipped_count']}).";

        echo json_encode(array_merge([
            'success' => true,
            'message' => $msg,
        ], $res), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Boto aprėpties žemėlapio duomenys (visi botai + visi kartotuvai su koordinatėmis ir telemetrijos laiku)
if ($action === 'bot_map_data') {
    try {
        $bots = $repository->getAllBots();
        $repeaters = $repository->getRepeatersForBotMap();
        echo json_encode([
            'success'   => true,
            'bots'      => $bots,
            'repeaters' => $repeaters,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Telemetrijos įrašų sąrašas su filtrais
if ($action === 'telemetry') {
    $filters = [
        'node_id' => $_GET['node_id'] ?? null,
        'type'    => $_GET['type'] ?? null,
        'from'    => $_GET['from'] ?? null,
        'to'      => $_GET['to'] ?? null,
    ];
    $limit   = max(1, min(500, (int)($_GET['limit'] ?? 50)));
    $offset  = max(0, (int)($_GET['offset'] ?? 0));
    $sortBy  = $_GET['sort_by'] ?? null;
    $sortDir = $_GET['sort_dir'] ?? 'desc';

    try {
        $result = $repository->getFilteredTelemetry($filters, $limit, $offset, $sortBy, $sortDir);
        echo json_encode(array_merge(['success' => true], $result), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// RAW paketų sąrašas debugginimui
if ($action === 'raw_packets') {
    $filters = [
        'node'        => $_GET['node'] ?? null,
        'bot_id'      => isset($_GET['bot_id']) && trim((string)$_GET['bot_id']) !== '' ? trim((string)$_GET['bot_id']) : null,
        'direction'   => $_GET['direction'] ?? null,
        'status'      => $_GET['status'] ?? null,
        'packet_type' => isset($_GET['packet_type']) && $_GET['packet_type'] !== '' ? $_GET['packet_type'] : null,
        'search'      => $_GET['search'] ?? null,
    ];
    $limit   = max(1, min(500, (int)($_GET['limit'] ?? 50)));
    $offset  = max(0, (int)($_GET['offset'] ?? 0));
    $sortBy  = $_GET['sort_by'] ?? null;
    $sortDir = $_GET['sort_dir'] ?? 'desc';

    try {
        if (($filters['status'] ?? '') === 'errors' || $offset === 0) {
            $repository->syncErrorsFromDecodedJson(100);
        }
        $result = $repository->getFilteredRawPackets($filters, $limit, $offset, $sortBy, $sortDir);
        echo json_encode(array_merge(['success' => true], $result), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Vieno RAW paketo pilna informacija
if ($action === 'raw_packet_detail') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas paketo ID']);
        exit;
    }

    try {
        $packet = $repository->getRawPacketDetails($id);
        if ($packet) {
            // Iššifruojame JSON laukus jei jie saugomi kaip string
            if (isset($packet['payload_json']) && is_string($packet['payload_json'])) {
                $decPayload = json_decode($packet['payload_json'], true);
                $packet['payload_json'] = ($decPayload !== null) ? $decPayload : $packet['payload_json'];
            }
            if (isset($packet['decoded_json']) && is_string($packet['decoded_json'])) {
                $decDecoded = json_decode($packet['decoded_json'], true);
                $packet['decoded_json'] = ($decDecoded !== null) ? $decDecoded : $packet['decoded_json'];
            }

            // Užtikriname, kad net su sugadintais UTF-8 simboliais JSON bus suformuotas
            $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE;
            if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
                $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
            }

            $encoded = json_encode(['success' => true, 'packet' => $packet], $flags);
            if ($encoded === false) {
                // Fallback jei vis tiek kilo kodavimo klaida
                $cleanPacket = array_map(function($val) {
                    if (is_string($val)) {
                        return mb_convert_encoding($val, 'UTF-8', 'UTF-8');
                    }
                    return $val;
                }, $packet);
                echo json_encode(['success' => true, 'packet' => $cleanPacket], $flags);
            } else {
                echo $encoded;
            }
        } else {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => "Paketas #{$id} nerastas duomenų bazėje"]);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// RAW paketo pakartotinis procesinimas (Reprocess)
if ($action === 'reprocess_packet') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $id = (int)($data['id'] ?? $_GET['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas paketo ID']);
        exit;
    }

    try {
        $processResult = $repository->processRecord($id, $decoder);
        echo json_encode([
            'success' => true,
            'message' => 'Paketas apdorotas iš naujo',
            'result'  => $processResult
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🧹 IŠVALYTI RAW PAKETUS (pagal pasirinktą kalendoriaus datą, senumą arba visus)
// -----------------------------------------------------------------------------
if ($action === 'clear_raw_packets') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $mode = isset($data['mode']) ? trim((string)$data['mode']) : 'before_date';
    $beforeDate = isset($data['before_date']) ? trim((string)$data['before_date']) : null;
    $dryRun = !empty($data['dry_run']);

    try {
        if ($dryRun) {
            $count = $repository->countRawPacketsForCleanup($mode, $beforeDate);
            echo json_encode([
                'success' => true,
                'dry_run' => true,
                'count'   => $count,
                'mode'    => $mode,
                'before_date' => $beforeDate,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }

        $deleted = $repository->clearRawPackets($mode, $beforeDate);
        $msg = ($mode === 'before_date' && $beforeDate)
            ? "Sėkmingai ištrinta {$deleted} RAW paketų, senesnių nei {$beforeDate}."
            : "Sėkmingai išvalyta {$deleted} RAW paketų.";
        echo json_encode([
            'success'     => true,
            'deleted'     => $deleted,
            'mode'        => $mode,
            'before_date' => $beforeDate,
            'message'     => $msg,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Eilės paketo apdorojimas (Batch Worker paleidimas per UI)
if ($action === 'process_queue_batch') {
    $limit = max(1, min(100, (int)($_POST['limit'] ?? $_GET['limit'] ?? 20)));
    $processed = 0;
    $results = [];

    try {
        for ($i = 0; $i < $limit; $i++) {
            $record = $repository->processNext($decoder);
            if ($record === null) {
                break;
            }
            $processed++;
            $results[] = [
                'id'         => $record['id'] ?? null,
                'status'     => $record['status'] ?? null,
                'error'      => $record['error'] ?? null,
                'type'       => $record['type'] ?? null,
                'direction'  => $record['direction'] ?? null,
            ];
        }

        echo json_encode([
            'success'   => true,
            'processed' => $processed,
            'results'   => $results
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 📋 Kartotuvų telemetrijos užklausų eilė (/api/repeater)
// -----------------------------------------------------------------------------
if ($action === 'node_queue') {
    try {
        $botId = isset($_GET['bot_id']) && trim($_GET['bot_id']) !== '' ? trim($_GET['bot_id']) : null;
        $monitoredOnly = !isset($_GET['monitored_only']) || ($_GET['monitored_only'] === '1' || $_GET['monitored_only'] === 'true');
        $search = isset($_GET['search']) && trim($_GET['search']) !== '' ? trim($_GET['search']) : null;

        $queue = $repository->getNodePollingQueue($botId, $monitoredOnly, $search);
        $bots = $repository->getAvailableBotSources();

        $totalCount = count($queue);
        $pendingFirst = 0;
        $successCount = 0;
        $timeoutCount = 0;
        $blockedCount = 0;
        $rateLimitedCount = 0;

        $inProgressCount = 0;

        foreach ($queue as $item) {
            if (!empty($item['is_blocked'])) $blockedCount++;
            elseif (!empty($item['is_rate_limited'])) $rateLimitedCount++;
            elseif ($item['attempt_status'] === 'in_progress') $inProgressCount++;
            elseif ($item['attempt_status'] === 'never') $pendingFirst++;
            elseif ($item['attempt_status'] === 'success') $successCount++;
            elseif ($item['attempt_status'] === 'timeout') $timeoutCount++;
        }

        echo json_encode([
            'success'   => true,
            'count'     => $totalCount,
            'queue'     => $queue,
            'bots'      => $bots,
            'stats'     => [
                'total'         => $totalCount,
                'pending_first' => $pendingFirst,
                'in_progress'   => $inProgressCount,
                'success'       => $successCount,
                'timeout'       => $timeoutCount,
                'blocked'       => $blockedCount,
                'rate_limited'  => $rateLimitedCount
            ]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🔄 Nuresetinti vieno mazgo requested_date (nukreipia į eilės pradžią)
// -----------------------------------------------------------------------------
if ($action === 'reset_requested_date') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $identifier = trim((string)($data['identifier'] ?? $data['node_id'] ?? $data['public_key'] ?? $_GET['identifier'] ?? ''));

    if ($identifier === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas mazgo identifikatorius (node_id arba public_key)']);
        exit;
    }

    try {
        $ok = $repository->resetNodeRequestedDate($identifier, true);
        if ($ok) {
            echo json_encode([
                'success' => true,
                'message' => 'Mazgas sėkmingai nukreiptas į eilės pradžią (requested_date išvalyta į NULL, fail=0)'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode([
                'success' => false,
                'error'   => 'Nepavyko atnaujinti requested_date šiam mazgui'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// ⚡ Nuresetinti visų mazgų requested_date
// -----------------------------------------------------------------------------
if ($action === 'reset_all_requested_dates') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $botId = isset($data['bot_id']) && trim((string)$data['bot_id']) !== '' ? strtoupper(trim((string)$data['bot_id'])) : null;
    $monitoredOnly = !isset($data['monitored_only']) || ($data['monitored_only'] === true || $data['monitored_only'] === '1' || $data['monitored_only'] === 1);

    try {
        $count = $repository->resetAllRequestedDates($botId, $monitoredOnly, true);
        $msg = $botId
            ? "Boto '{$botId}' kartotuvai ({$count} vnt.) nuresetinti: klaidų skaičius = 0, eilė atstatyta į pradžią."
            : "Išvalyta {$count} kartotuvų requested_date data ir nuresetinti fail skaičiai. Eilė atstatyta.";
        echo json_encode([
            'success' => true,
            'message' => $msg,
            'bot_id'  => $botId,
            'count'   => $count
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🧹 Nuresetinti vieno mazgo nesėkmingų bandymų (fail) skaičių į 0
// -----------------------------------------------------------------------------
if ($action === 'reset_node_fail_count') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $identifier = trim((string)($data['identifier'] ?? $data['node_id'] ?? $data['public_key'] ?? $_GET['identifier'] ?? ''));

    if ($identifier === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas mazgo identifikatorius (node_id arba public_key)']);
        exit;
    }

    try {
        $ok = $repository->resetNodeFailCount($identifier);
        if ($ok) {
            echo json_encode([
                'success' => true,
                'message' => 'Mazgo nesėkmingų bandymų (fail) skaičius sėkmingai nustatytas į 0'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode([
                'success' => false,
                'error'   => 'Nepavyko nuresetinti fail skaičiaus šiam mazgui'
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🧹 Nuresetinti visų mazgų nesėkmingų bandymų (fail) skaičių į 0
// -----------------------------------------------------------------------------
if ($action === 'reset_all_fail_counts') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $botId = isset($data['bot_id']) && trim($data['bot_id']) !== '' ? trim($data['bot_id']) : null;

    try {
        $count = $repository->resetAllFailCounts($botId);
        echo json_encode([
            'success' => true,
            'message' => "Sėkmingai nuresetintas {$count} mazgų fail skaičius į 0. Mazgai vėl gali būti imami į eilę.",
            'count'   => $count
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🌐 API UŽKLAUSŲ ŽURNALO SĄRAŠAS (su paieška ir filtrais)
// -----------------------------------------------------------------------------
if ($action === 'api_logs') {
    $limit  = isset($_GET['limit']) ? min(200, max(1, (int)$_GET['limit'])) : 50;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

    $filters = [
        'search'      => $_GET['search'] ?? '',
        'ip'          => $_GET['ip'] ?? '',
        'endpoint'    => $_GET['endpoint'] ?? 'all',
        'method'      => $_GET['method'] ?? 'all',
        'client_type' => $_GET['client_type'] ?? 'all',
        'bot_id'      => $_GET['bot_id'] ?? 'all',
        'status'      => $_GET['status'] ?? 'all',
    ];

    $sortBy  = isset($_GET['sort_by']) && trim($_GET['sort_by']) !== '' ? trim($_GET['sort_by']) : 'id';
    $sortDir = isset($_GET['sort_dir']) && trim($_GET['sort_dir']) !== '' ? trim($_GET['sort_dir']) : 'DESC';

    try {
        $result     = $repository->getFilteredApiLogs($filters, $limit, $offset, $sortBy, $sortDir);
        $stats      = $repository->getApiLogStats();
        $blockRules = $repository->getApiBlockRules();

        echo json_encode([
            'success'        => true,
            'stats'          => $stats,
            'block_rules'    => $blockRules,
            'total_filtered' => $result['total_filtered'],
            'limit'          => $limit,
            'offset'         => $offset,
            'items'          => $result['items'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🌐 VIENO API LOGO DETALI INFORMACIJA (Pilnas JSON atsakymas, request body, headers)
// -----------------------------------------------------------------------------
if ($action === 'api_log_detail') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas API logo ID']);
        exit;
    }

    try {
        $item = $repository->getApiLogDetail($id);
        if (!$item) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => "API logas #{$id} nerastas"]);
            exit;
        }

        $activeBlockRule = $repository->findMatchingApiBlockRule(
            (string)($item['ip_address'] ?? ''),
            (string)($item['user_agent'] ?? '')
        );

        echo json_encode([
            'success'           => true,
            'item'              => $item,
            'active_block_rule' => $activeBlockRule,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🚫 AKTYVIŲ API BLOKAVIMO TAISYKLIŲ SĄRAŠAS
// -----------------------------------------------------------------------------
if ($action === 'api_block_rules') {
    try {
        $rules = $repository->getApiBlockRules();
        echo json_encode([
            'success' => true,
            'count'   => count($rules),
            'rules'   => $rules,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🚫 UŽBLOKUOTI API KLIENTĄ PAGAL IP IR USER-AGENT (grąžins tuščią 404)
// -----------------------------------------------------------------------------
if ($action === 'block_api_client') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $ipAddress      = isset($data['ip_address']) ? trim((string)$data['ip_address']) : '';
    $userAgent      = isset($data['user_agent']) ? (string)$data['user_agent'] : '';
    $matchUserAgent = !array_key_exists('match_user_agent', $data) ? true : (bool)$data['match_user_agent'];
    $clientType     = isset($data['client_type']) && trim((string)$data['client_type']) !== '' ? trim((string)$data['client_type']) : null;
    $reason         = isset($data['reason']) && trim((string)$data['reason']) !== '' ? trim((string)$data['reason']) : null;

    if ($ipAddress === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nenurodytas IP adresas blokavimui']);
        exit;
    }

    try {
        $rule  = $repository->addApiBlockRule($ipAddress, $userAgent, $matchUserAgent, $clientType, $reason);
        $rules = $repository->getApiBlockRules();
        $msg = !empty($rule['already_exists'])
            ? "Šis IP ({$ipAddress}) ir klientas jau yra užblokuotas."
            : "Klientas ({$ipAddress}) užblokuotas! Jam bus grąžinamas tuščias 404 atsakymas.";

        echo json_encode([
            'success' => true,
            'rule'    => $rule,
            'rules'   => $rules,
            'message' => $msg,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🔓 ATBLOKUOTI API KLIENTĄ (pagal taisyklės ID arba IP + User-Agent)
// -----------------------------------------------------------------------------
if ($action === 'unblock_api_client') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $ruleId    = isset($data['id']) ? (int)$data['id'] : 0;
    $ipAddress = isset($data['ip_address']) ? trim((string)$data['ip_address']) : '';
    $userAgent = isset($data['user_agent']) ? (string)$data['user_agent'] : '';

    try {
        $removed = 0;
        if ($ruleId > 0) {
            $removed = $repository->deleteApiBlockRule($ruleId) ? 1 : 0;
        } elseif ($ipAddress !== '') {
            $removed = $repository->unblockApiClient($ipAddress, $userAgent);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Nenurodytas taisyklės ID arba IP adresas']);
            exit;
        }

        $rules = $repository->getApiBlockRules();
        echo json_encode([
            'success' => true,
            'removed' => $removed,
            'rules'   => $rules,
            'message' => $removed > 0
                ? 'Klientas sėkmingai atblokuotas!'
                : 'Atitinkančios blokavimo taisyklės nerasta.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// 🧹 IŠVALYTI API LOGUS
// -----------------------------------------------------------------------------
if ($action === 'clear_api_logs') {
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Metodas nepalaikomas']);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $mode = isset($data['mode']) ? trim((string)$data['mode']) : 'all';

    try {
        $deleted = $repository->clearApiLogs($mode);
        echo json_encode([
            'success' => true,
            'deleted' => $deleted,
            'message' => "Išvalyta {$deleted} API žurnalo įrašų."
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// Jei veiksmas neatpažintas
http_response_code(400);
echo json_encode(['success' => false, 'error' => "Neatpažintas veiksmas: '{$action}'"]);
