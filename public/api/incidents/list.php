<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-4sdj.hatchable.site');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store');

function listResponse(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');
    listResponse(405, ['success' => false, 'message' => 'Use GET to retrieve emergency reports.']);
}

try {
    $databaseFile = dirname(_DIR_, 3) . '/src/database.php';
    if (!is_file($databaseFile)) {
        throw new RuntimeException('Database connection helper was not found.');
    }
    require_once $databaseFile;
    $pdo = getDatabaseConnection();
    // Keep older deployments compatible while adding barangay to the incident list.
    $pdo->exec("ALTER TABLE public.emergency_incidents ADD COLUMN IF NOT EXISTS barangay VARCHAR(120)");

    $sql = "SELECT incident_id, emergency_type, barangay, description, persons_affected,
                   latitude, longitude, gps_accuracy, photo_path, status,
                   reported_at, updated_at
            FROM public.emergency_incidents
            ORDER BY reported_at DESC";
    $stmt = $pdo->query($sql);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int)$incident['incident_id'];
        $incident['persons_affected'] = (int)$incident['persons_affected'];
        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if ($incident[$field] !== null && is_numeric($incident[$field])) {
                $incident[$field] = (float)$incident[$field];
            }
        }
    }
    unset($incident);

    listResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO incident list API error: ' . $e->getMessage());
    listResponse(500, ['success' => false, 'message' => 'Unable to retrieve emergency reports. Please check the database table and Render logs.']);
}
