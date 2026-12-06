<?php
declare(strict_types=1);

/*
 * MDRRMO Incident List API
 * GET /api/incidents/list.php
 *
 * Optional query parameters:
 *   status=Reported        filter by status (case-insensitive)
 *   type=Flood             filter by emergency type (case-insensitive)
 *   id=23                  return only one incident
 *   since_id=22            return only incidents with incident_id > 22 (for polling)
 *   limit=100              1..500, default 100
 *
 * Response keeps the old fields (success, message, count, data) so the
 * Constituents Website keeps working, and adds:
 *   latest_incident_id     highest incident_id in the whole table
 *   server_time            current server time (ISO 8601, UTC)
 *   summary                totals for the Command Center stat cards
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIncidentListResponse(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}
@@ -37,102 +55,148 @@ function mdrrmoIncidentListResponse(int $statusCode, array $payload): void
    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException(
            'Database connection helper not found.'
        );
        throw new RuntimeException('Database connection helper not found.');
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined.'
        );
        throw new RuntimeException('getDatabaseConnection() is not defined.');
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid PDO database connection.'
        );
        throw new RuntimeException('Invalid PDO database connection.');
    }

    $sql = '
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
    ';

    $where  = ' WHERE 1 = 1';
    $params = [];

    // Return a single incident by ID.
    $incidentId = filter_input(
        INPUT_GET,
        'id',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if (is_int($incidentId)) {
        $where .= ' AND incident_id = :id';
        $params['id'] = $incidentId;
    }

    // Return only incidents newer than a known ID (used by Command Center polling).
    $sinceId = filter_input(
        INPUT_GET,
        'since_id',
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 0]]
    );

    if (is_int($sinceId)) {
        $where .= ' AND incident_id > :since_id';
        $params['since_id'] = $sinceId;
    }

    // Filter by incident status.
    if (isset($_GET['status']) && trim((string) $_GET['status']) !== '') {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $where .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    // Filter by emergency type.
    if (isset($_GET['type']) && trim((string) $_GET['type']) !== '') {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $where .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    // Limit results.
    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );
    $requestedLimit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT);

    if ($requestedLimit === false || $requestedLimit === null) {
    if (!is_int($requestedLimit)) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= ' ORDER BY reported_at DESC NULLS LAST,
              incident_id DESC LIMIT ' . $limit;
    $sql = '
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
    ' . $where . '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int) $incident['incident_id'];
        $incident['persons_affected'] = (int) $incident['persons_affected'];
        $incident['incident_id']      = (int) $incident['incident_id'];
        $incident['persons_affected'] = (int) ($incident['persons_affected'] ?? 0);

        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) {
                $incident[$field] = (float) $incident[$field];
            } else {
                $incident[$field] = null;
            }
        }
    }

    unset($incident);

    // Summary for the stat cards (whole table, not affected by filters or limit).
    $summaryStmt = $pdo->query("
        SELECT
            COALESCE(NULLIF(LOWER(TRIM(status)), ''), 'unknown') AS status_key,
            COUNT(*) AS total,
            COALESCE(SUM(persons_affected), 0) AS persons
        FROM public.emergency_incidents
        GROUP BY 1
    ");

    $byStatus      = [];
    $totalReports  = 0;
    $totalPersons  = 0;

    foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byStatus[$row['status_key']] = (int) $row['total'];
        $totalReports += (int) $row['total'];
        $totalPersons += (int) $row['persons'];
    }

    $latestId = (int) $pdo
        ->query('SELECT COALESCE(MAX(incident_id), 0) FROM public.emergency_incidents')
        ->fetchColumn();

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
        'success'            => true,
        'message'            => 'Emergency reports retrieved successfully.',
        'count'              => count($incidents),
        'latest_incident_id' => $latestId,
        'server_time'        => gmdate('c'),
        'summary'            => [
            'total_reports'          => $totalReports,
            'total_persons_affected' => $totalPersons,
            'by_status'              => (object) $byStatus
        ],
        'data'               => $incidents
    ]);

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident list API error: ' . $e->getMessage()
    );
    error_log('MDRRMO incident list API error: ' . $e->getMessage());

    mdrrmoIncidentListResponse(500, [
        'success' => false,
