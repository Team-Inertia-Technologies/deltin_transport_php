<?php
// error_reporting(E_ALL);
// ini_set('display_errors', 0);
$NO_REDIRECT = $NO_PRELOAD = 1;
include "../../includes/common_api.php";
date_default_timezone_set('Asia/Calcutta');

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Expires: " . gmdate("D, d M Y H:i:s", 1) . " GMT");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$postdata = file_get_contents("php://input");
$request = json_decode($postdata);

$token      = trim($request->token);
$booking_id = intval($request->id);

if (!$token || !$booking_id) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        "statusCode" => 400,
        "error" => [
            "message" => "Missing token or booking_id."
        ]
    ]);
    exit;
}

$userid = DecodeParam($token);

// -------------------- VERIFY TOKEN --------------------
$q = "SELECT iDriverID, vName FROM driver WHERE iDriverID='$userid' AND cStatus='A'";
$r = sql_query($q, 'AUTH.DETAILS');

if (!sql_num_rows($r)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        'statusCode' => 400,
        "error" => [
            "message" => "Invalid Token."
        ]
    ]);
    exit;
}

$driverID = intval($userid);


// -------------------- UPDATE TRIP STATUS TO STARTED --------------------
$log_id = NextID('iLogID', 'fleet_booking_log');
$NOW = NOW;
$query = "UPDATE fleet_booking SET cType='C', vDropTime = '$NOW' WHERE iFleet_BookingID='$booking_id' AND iDriverID='$driverID'";
sql_query("INSERT INTO fleet_booking_log (iLogID, iFleet_BookingID, cRefType, vRefName, dtAdded, iUserID, cStatus) VALUES ($log_id, '$booking_id', 'C', 'Trip Compeleted', '$NOW', '$driverID', 'A')", 'TRIP.LOG');
$result = sql_query($query, 'TRIP.START');
if (sql_affected_rows() > 0) {
    require_once __DIR__ . '/../fleet/ft_app_booking.php';
    $appSync = pushFleetBookingToApp($booking_id);
    $responsePayload = [
        "statusCode" => 200,
        "message" => "Trip completed successfully."
    ];
    if (empty($appSync['ok']) && ($appSync['message'] ?? '') !== 'Not an app request') {
        $responsePayload['appSync'] = $appSync['message'] ?? 'App update failed';
    } elseif (($appSync['message'] ?? '') === 'App request updated') {
        $responsePayload['appSync'] = 'updated';
    }
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode($responsePayload);
} else {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        "statusCode" => 400,
        "error" => [
            "message" => "Failed to start trip. Please check booking ID and driver ID."
        ]
    ]);
}
