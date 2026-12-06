<?php
declare(strict_types=1);

/*
 * MDRRMO Incident View API
 * GET /api/incidents/view.php?id=23
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentViewResponse(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if (!is_int($id)) {
        mdrrmoIncidentViewResponse(400, [
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
    }

    // Same helper as list.php.
    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException('Database connection helper not found.');
    }

    require_once $databaseFile;

    $pdo = getDatabaseConnection();

    $stmt = $pdo->prepare('
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            photo_path,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE incident_id = :id
        LIMIT 1
    ');
    $stmt->execute(['id' => $id]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        mdrrmoIncidentViewResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    $incident['incident_id']      = (int) $incident['incident_id'];
    $incident['persons_affected'] = (int) ($incident['persons_affected'] ?? 0);

    foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
        $incident[$field] = (isset($incident[$field]) && is_numeric($incident[$field]))
            ? (float) $incident[$field]
            : null;
    }

    mdrrmoIncidentViewResponse(200, [
        'success' => true,
        'message' => 'Emergency report retrieved successfully.',
        'data'    => $incident
    ]);

} catch (Throwable $e) {
    error_log('MDRRMO incident view API error: ' . $e->getMessage());

    mdrrmoIncidentViewResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve the emergency report.'
    ]);
}
