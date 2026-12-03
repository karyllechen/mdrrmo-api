
<?php
declare(strict_types=1);

/**
 * ==========================================================
 * MDRRMO EMERGENCY REPORTING API
 * ==========================================================
 * Endpoint: POST /api/incidents/create.php
 *
 * Features:
 * - CORS support for Hatchable websites
 * - JSON and FormData support
 * - Emergency information validation
 * - GPS coordinate validation
 * - Optional photo validation
 * - PostgreSQL database insertion
 * - PostGIS geometry generation
 * - JSON success and error responses
 * ==========================================================
 */

// ==========================================================
// 1. CORS CONFIGURATION
// ==========================================================

$allowedOrigins = [
    'https://mdrrmo-constituents-rl0t.hatchable.site',
    'https://mdrrmo-emergency-uyf0.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
}

header('Vary: Origin');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

// ==========================================================
// 2. JSON RESPONSE FUNCTION
// ==========================================================

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// ==========================================================
// 3. HANDLE CORS PREFLIGHT
// ==========================================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only POST requests are allowed
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// ==========================================================
// 4. PROCESS EMERGENCY REPORT
// ==========================================================

try {

    // Load PostgreSQL database connection
    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // ------------------------------------------------------
    // Accept JSON or FormData
    // ------------------------------------------------------

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {

        $rawInput = file_get_contents('php://input');

        $data = json_decode(
            $rawInput ?: '',
            true
        );

        if (!is_array($data)) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {

        $data = $_POST;
    }

    // ------------------------------------------------------
    // Retrieve submitted information
    // ------------------------------------------------------

    $emergencyType = trim(
        (string)($data['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($data['description'] ?? '')
    );

    $personsRaw = $data['persons_affected'] ?? null;

    $latitudeRaw = $data['latitude'] ?? null;

    $longitudeRaw = $data['longitude'] ?? null;

    $accuracyRaw = $data['gps_accuracy'] ?? null;

    // ------------------------------------------------------
    // Validate emergency type
    // ------------------------------------------------------

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {

        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // ------------------------------------------------------
    // Validate description
    // ------------------------------------------------------

    if ($description === '') {

        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {

        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

    // ------------------------------------------------------
    // Validate persons affected
    // ------------------------------------------------------

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // ------------------------------------------------------
    // Validate GPS coordinates
    // ------------------------------------------------------

    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;

    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {

        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // ------------------------------------------------------
    // Validate GPS accuracy
    // ------------------------------------------------------

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_numeric($accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // ------------------------------------------------------
    // Optional photo validation
    // ------------------------------------------------------

    // Actual photo storage is not implemented here.
    // A separate file-storage process is required.

    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {

            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed. Please try again.'
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {

            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $mime = $finfo->file(
            $_FILES['photo']['tmp_name']
        );

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {

            respond(422, [
                'success' => false,
                'message' => 'Upload a valid JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    // ======================================================
    // 5. DATABASE CONNECTION
    // ======================================================

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    // ======================================================
    // 6. INSERT EMERGENCY REPORT
    // ======================================================

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )

        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,

            ST_SetSRID(
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            ),

            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )

        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([

        ':emergency_type' => $emergencyType,

        ':latitude' => $latitude,

        ':longitude' => $longitude,

        ':gps_accuracy' => $accuracy,

        ':geom_longitude' => $longitude,

        ':geom_latitude' => $latitude,

        ':description' => $description,

        ':persons_affected' => $personsAffected

    ]);

    // ======================================================
    // 7. GET INSERTED INCIDENT
    // ======================================================

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {

        throw new RuntimeException(
            'Database did not return the created incident.'
        );
    }

    // ======================================================
    // 8. SUCCESS RESPONSE
    // ======================================================

    respond(201, [

        'success' => true,

        'message' => 'Emergency report submitted successfully!',

        'incident_id' => (int)$incident['incident_id'],

        'reported_at' => $incident['reported_at']

    ]);

} catch (Throwable $e) {

    // ======================================================
    // 9. ERROR HANDLING
    // ======================================================

    error_log(
        'MDRRMO Emergency API Error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [

        'success' => false,

        'message' => 'Unable to save the emergency report. Please try again later.'

    ]);
}
