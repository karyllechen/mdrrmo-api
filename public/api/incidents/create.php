
<?php

// Return JSON responses
header('Content-Type: application/json; charset=UTF-8');

// Allowed frontend websites
$allowedOrigins = [
    'https://mdrrmo-constituents-rl0t.hatchable.site',
    'https://mdrrmo-emergency-uyf0.hatchable.site'
];

// Handle CORS
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

// Handle browser preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// JSON response helper
function sendResponse($success, $message, $statusCode = 200, $data = null)
{
    http_response_code($statusCode);

    $response = [
        'success' => $success,
        'message' => $message
    ];

    if ($data !== null) {
        $response['data'] = $data;
    }

    echo json_encode($response);
    exit;
}

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', 405);
}

// Read JSON request body
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

// Also support regular form submissions
if (!is_array($input)) {
    $input = $_POST;
}

// Read submitted fields
$emergencyType = trim($input['emergency_type'] ?? '');
$description = trim($input['description'] ?? '');

$personsAffected = $input['persons_affected'] ?? null;
$latitude = $input['latitude'] ?? null;
$longitude = $input['longitude'] ?? null;
$gpsAccuracy = $input['gps_accuracy'] ?? null;

// Validate required fields
if (
    $emergencyType === '' ||
    $description === '' ||
    $personsAffected === null ||
    $latitude === null ||
    $longitude === null
) {
    sendResponse(false, 'Please complete all required fields.', 400);
}

// Validate emergency type length
if (strlen($emergencyType) > 100) {
    sendResponse(false, 'Emergency type is too long.', 400);
}

// Validate description length
if (strlen($description) > 5000) {
    sendResponse(false, 'Description must not exceed 5000 characters.', 400);
}

// Validate affected persons
if (
    filter_var($personsAffected, FILTER_VALIDATE_INT) === false ||
    (int)$personsAffected < 0
) {
    sendResponse(false, 'Invalid number of persons affected.', 400);
}

// Validate latitude and longitude
if (
    !is_numeric($latitude) ||
    !is_numeric($longitude)
) {
    sendResponse(false, 'Invalid incident coordinates.', 400);
}

$latitude = (float)$latitude;
$longitude = (float)$longitude;

if ($latitude < -90 || $latitude > 90) {
    sendResponse(false, 'Latitude must be between -90 and 90.', 400);
}

if ($longitude < -180 || $longitude > 180) {
    sendResponse(false, 'Longitude must be between -180 and 180.', 400);
}

// Validate optional GPS accuracy
if ($gpsAccuracy !== null && $gpsAccuracy !== '') {
    if (!is_numeric($gpsAccuracy) || (float)$gpsAccuracy < 0) {
        sendResponse(false, 'Invalid GPS accuracy value.', 400);
    }

    $gpsAccuracy = (float)$gpsAccuracy;
} else {
    $gpsAccuracy = null;
}

try {

    // Connect to the database
    // This path assumes src/db_connection.php is at the project root.
    require_once __DIR__ . '/../../src/db_connection.php';

    // The database connection file must provide a PDO connection
    // using the variable $pdo.
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new Exception('Database connection variable $pdo was not found.');
    }

    // Save the emergency incident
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
                ST_MakePoint(:longitude_geom, :latitude_geom),
                4326
            ),
            :description,
            :persons_affected,
            :status,
            NOW(),
            NOW()
        )
        RETURNING *
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $gpsAccuracy,
        ':longitude_geom' => $longitude,
        ':latitude_geom' => $latitude,
        ':description' => $description,
        ':persons_affected' => (int)$personsAffected,
        ':status' => 'Pending'
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    sendResponse(
        true,
        'Emergency report submitted successfully!',
        201,
        [
            'incident' => $incident
        ]
    );

} catch (PDOException $e) {

    // Log the detailed error on the server, not in the public response
    error_log('Emergency database error: ' . $e->getMessage());

    sendResponse(
        false,
        'Unable to save the emergency report. Please try again later.',
        500
    );

} catch (Throwable $e) {

    error_log('Emergency API error: ' . $e->getMessage());

    sendResponse(
        false,
        'An unexpected server error occurred.',
        500
    );
}
