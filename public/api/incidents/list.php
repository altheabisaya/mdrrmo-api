<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Response System
 * Command Center - Incident List API
 *
 * GET /api/incidents/list.php
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle browser preflight.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Allow GET only.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

try {

    /**
     * Correct Render database helper location:
     * /var/www/src/db_connection.php
     *
     * Current file:
     * /var/www/html/api/incidents/list.php
     */
    $databaseFile = dirname(__DIR__, 3)
        . '/src/db_connection.php';

    if (!is_file($databaseFile)) {
        throw new RuntimeException(
            'Database helper file does not exist: ' . $databaseFile
        );
    }

    if (!is_readable($databaseFile)) {
        throw new RuntimeException(
            'Database helper is not readable.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() was not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid PostgreSQL PDO connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    /**
     * Build incident query.
     */
    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE 1 = 1
    ";

    $params = [];

    // Filter by incident status.
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= "
            AND LOWER(status) = LOWER(:status)
        ";

        $params['status'] = trim(
            (string) $_GET['status']
        );
    }

    // Filter by emergency type.
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= "
            AND LOWER(emergency_type) = LOWER(:type)
        ";

        $params['type'] = trim(
            (string) $_GET['type']
        );
    }

    // Validate limit.
    $requestedLimit = filter_var(
        $_GET['limit'] ?? 100,
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= "
        ORDER BY
            reported_at DESC NULLS LAST,
            incident_id DESC
        LIMIT " . (int) $limit;

    // Execute query.
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll();

    // Convert numeric fields.
    foreach ($incidents as &$incident) {

        if (isset($incident['incident_id'])) {
            $incident['incident_id'] =
                (int) $incident['incident_id'];
        }

        if (
            isset($incident['persons_affected']) &&
            is_numeric($incident['persons_affected'])
        ) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                isset($incident[$field]) &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] =
                    (float) $incident[$field];
            }
        }
    }

    unset($incident);

    // Successful response.
    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    // Keep technical details in Render logs.
    error_log(
        'MDRRMO Incident List Error: ' .
        $e->getMessage()
    );

    mdrrmoIncidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check Render server logs.'
    ]);
}
