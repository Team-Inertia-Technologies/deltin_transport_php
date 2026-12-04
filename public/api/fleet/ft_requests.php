<?php
// ini_set('display_errors', 1);
// error_reporting(E_ALL);

include "../../includes/common_api.php";
include "../api_common.php";
header('Content-Type: application/json');
$postdata = file_get_contents("php://input");

$request = json_decode($postdata, true);
$_REQUEST = array_merge($_REQUEST, $request ?? []);
$mode = $_REQUEST['mode'] ?? '';
$Token = $_REQUEST['token'] ?? '';
$user_id = intval(DecodeParam($Token));
$userCheckSql = "SELECT iUserID FROM users WHERE iUserID = $user_id AND cStatus = 'A'";
$userCheckRes = sql_query($userCheckSql);

if (sql_num_rows($userCheckRes) == 0) {
    echo json_encode([
        "error" => [
            "message" => "User not found or inactive"
        ],
        "statusCode" => 401
    ]);
    exit;
}
$NOW = NOW;
function getRoadDistance($startLat, $startLng, $endLat, $endLng)
{
    if (!defined('HEIGIT_DISTACE_API_KEY') || empty(HEIGIT_DISTACE_API_KEY)) {
        return 0;
    }

    if ($startLat === null || $startLng === null || $endLat === null || $endLng === null) {
        return 0;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => "https://api.openrouteservice.org/v2/directions/driving-car",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            "Authorization: " . HEIGIT_DISTACE_API_KEY,
            "Content-Type: application/json"
        ],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            "coordinates" => [
                [(float)$startLng, (float)$startLat],
                [(float)$endLng, (float)$endLat]
            ]
        ])
    ]);

    $response = curl_exec($ch);

    if (curl_errno($ch)) {
        curl_close($ch);
        return 0;
    }

    curl_close($ch);

    $data = json_decode($response, true);

    if (isset($data['routes'][0]['summary']['distance'])) {
        return round($data['routes'][0]['summary']['distance'] / 1000, 2);
    }

    return 0;
}

function getFleetVendorStationOpts()
{
 
    $stationVendorsMap = [];
    $stationAssocSql = "SELECT vsa.iFlt_StationID AS iStationID, v.iVendorID, v.vName AS vendorName
                        FROM vendor_station_assoc vsa
                        INNER JOIN vendor v ON vsa.iVendorID = v.iVendorID AND v.cStatus = 'A'
                        LEFT JOIN fleet_station fs ON vsa.iFlt_StationID = fs.iFlt_StationID AND fs.cStatus = 'A'
                        ORDER BY fs.iRank, v.vName";
    $stationAssocRes = sql_query($stationAssocSql);
    while ($assocRow = sql_fetch_assoc($stationAssocRes)) {
        $stationId = intval($assocRow['iStationID']);
        if (!$stationId) continue;

        if (!isset($stationVendorsMap[$stationId])) {
            $stationVendorsMap[$stationId] = [];
        }
        $stationVendorsMap[$stationId][] = [
            'id'   => intval($assocRow['iVendorID']),
            'name' => db_output2($assocRow['vendorName'] ?? '')
        ];
    }

    $AREA_ARR_RAW = GetXArrFromYID("SELECT iFlt_StationID, vName FROM fleet_station WHERE cStatus='A' ORDER BY iRank", "3");
    $stationVendorOpt = [];
    foreach ($AREA_ARR_RAW as $id => $label) {
        $stationId = intval($id);
        $stationVendorOpt[] = [
            'id'      => $stationId,
            'label'   => $label,
            'vendors' => $stationVendorsMap[$stationId] ?? []
        ];
    }


    $vendorOpt = [['id' => 0, 'name' => 'Choose']];
    $vendorRes = sql_query("SELECT iVendorID, vName FROM vendor WHERE cStatus = 'A' ORDER BY vName");
    while ($vendorRow = sql_fetch_assoc($vendorRes)) {
        $vendorOpt[] = [
            'id'   => intval($vendorRow['iVendorID']),
            'name' => db_output2($vendorRow['vName'])
        ];
    }

    return [
        'stationVendorOpt' => $stationVendorOpt,
        'vendorOpt'        => $vendorOpt
    ];
}

function getFleetBookedByNames()
{
    $bookedByOpt = [];
    $seen = [];
    $bookedByRes = sql_query("SELECT DISTINCT TRIM(vBookedBy) AS vBookedBy FROM fleet_booking WHERE vBookedBy IS NOT NULL AND TRIM(vBookedBy) != '' ORDER BY TRIM(vBookedBy)");
    while ($bbRow = sql_fetch_assoc($bookedByRes)) {
        $name = db_output2($bbRow['vBookedBy']);
        $key = strtolower($name);
        if ($name === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $bookedByOpt[] = $name;
    }
    return $bookedByOpt;
}

function isListOfBookingItems($arr)
{
    if (!is_array($arr) || empty($arr)) {
        return false;
    }
    $first = reset($arr);
    if (!is_array($first)) {
        return false;
    }
    return array_key_exists('guestID', $first)
        || array_key_exists('name', $first)
        || array_key_exists('pickUpDateTime', $first)
        || array_key_exists('bookedFor', $first);
}

function getAddBookingItems($requestBody)
{
    if (isset($_REQUEST['requests']) && isListOfBookingItems($_REQUEST['requests'])) {
        return array_values($_REQUEST['requests']);
    }
    if (isset($_REQUEST['bookings']) && isListOfBookingItems($_REQUEST['bookings'])) {
        return array_values($_REQUEST['bookings']);
    }
    if (isset($requestBody['data']) && isListOfBookingItems($requestBody['data'])) {
        return array_values($requestBody['data']);
    }
    if (isset($_REQUEST['data']) && isListOfBookingItems($_REQUEST['data'])) {
        return array_values($_REQUEST['data']);
    }
    if (isListOfBookingItems($requestBody)) {
        return array_values($requestBody);
    }

    $numericItems = [];
    $source = is_array($requestBody) ? $requestBody : $_REQUEST;
    foreach ($source as $key => $value) {
        if ((is_int($key) || ctype_digit((string)$key)) && is_array($value)
            && (array_key_exists('guestID', $value) || array_key_exists('name', $value) || array_key_exists('pickUpDateTime', $value))) {
            $numericItems[] = $value;
        }
    }
    if (!empty($numericItems)) {
        return $numericItems;
    }

    return [$_REQUEST];
}

function fleetRateChartLocations()
{
    $rateChartLocations = [];
    $locRes = sql_query("SELECT l.iRateChartLocID, l.iVenChartType, l.vName AS locName, t.vName AS typeName
                         FROM ft_ratechart_location l
                         INNER JOIN ft_ratechart_type t ON t.iVenChartType = l.iVenChartType AND t.cStatus = 'A'
                         WHERE l.cStatus = 'A' AND l.iRateChartLocID > 0
                         ORDER BY t.iRank, t.vName, l.iRank, l.vName");
    if (!$locRes) {
        return $rateChartLocations;
    }
    while ($loc = sql_fetch_assoc($locRes)) {
        $typeId = intval($loc['iVenChartType']);
        if (!isset($rateChartLocations[$typeId])) {
            $rateChartLocations[$typeId] = [
                'chartType' => $typeId,
                'typeName' => db_output2($loc['typeName'] ?? ''),
                'locations' => []
            ];
        }
        $rateChartLocations[$typeId]['locations'][] = [
            'rateChartLocID' => intval($loc['iRateChartLocID']),
            'vLocationName' => db_output2($loc['locName'] ?? '')
        ];
    }
    return array_values($rateChartLocations);
}

function addFleetBookingItem($item, $user_id, &$guestIdByMobile)
{
    $item = is_array($item) ? $item : [];

    $cBookingFor = db_input($item['bookedFor'] ?? '');
    $iBookedBy = intval($item['bookedBy'] ?? 0);
    $bookedByName = db_input($item['bookedByName'] ?? '');
    $iFleet_TrvPurID = intval($item['travelPurpose'] ?? 0);
    $iFleet_TrvTypeID = intval($item['travelType'] ?? 0);
    $iFleet_BKCatID = intval($item['bookingCat'] ?? 0);
    $iPropertyID = intval($item['property'] ?? 0);

    $vName = db_input($item['name'] ?? '');
    $vMobileNo = db_input($item['mob'] ?? '');
    $iPax = intval($item['pax'] ?? 0);
    $iBaggage = intval($item['baggage'] ?? 0);

    $pickUpLocData = $item['pickUpLoc'] ?? [];
    $dropLocData = $item['dropLoc'] ?? [];
    if (!is_array($pickUpLocData)) {
        $pickUpLocData = [];
    }
    if (!is_array($dropLocData)) {
        $dropLocData = [];
    }

    $vPickUpLocation = db_input($pickUpLocData['loc'] ?? '');
    $vDropLocation = db_input($dropLocData['loc'] ?? '');

    $vLatLong_From = '';
    if (!empty($pickUpLocData['lat']) && !empty($pickUpLocData['lng'])) {
        $vLatLong_From = $pickUpLocData['lat'] . ',' . $pickUpLocData['lng'];
    }

    $vLatLong_To = '';
    if (!empty($dropLocData['lat']) && !empty($dropLocData['lng'])) {
        $vLatLong_To = $dropLocData['lat'] . ',' . $dropLocData['lng'];
    }

    $distance = getRoadDistance(
        $pickUpLocData['lat'] ?? '',
        $pickUpLocData['lng'] ?? '',
        $dropLocData['lat'] ?? '',
        $dropLocData['lng'] ?? ''
    );
    if (!$distance) {
        $distance = 0;
    }

    $vPickUpTime = (!empty($item['pickUpDateTime'])) ? $item['pickUpDateTime'] : null;

    $iVehicleCatID = intval($item['vehiCat'] ?? 0);
    $vInstructions = db_input($item['intruc'] ?? '');
    $vRemarks = db_input($item['remarks'] ?? '');
    $vTravelNotes = db_input($item['travelNotes'] ?? '');
    $vLandmark = db_input($item['landMark'] ?? '');
    $cDisposal = isset($item['disposal']) ? $item['disposal'] : 'N';
    $disposalFlag = strtoupper(trim((string)$cDisposal));
    $cReturnTrip = ($disposalFlag === 'Y' || $disposalFlag === '1' || $disposalFlag === 'YES' || $disposalFlag === 'TRUE')
        ? 'N'
        : ((strtoupper(trim((string)($item['returnTrip'] ?? 'N'))) === 'Y') ? 'Y' : 'N');
    $vReturnTime = !empty($item['returnTime']) ? db_input($item['returnTime']) : null;

    $iGuestID = intval($item['guestID'] ?? 0);
    $iFStaffID = intval($item['staffID'] ?? 0);
    $iVendorID = intval($item['vendorID'] ?? 0);
    $iFleet_StationID = intval($item['stationID'] ?? 0);
    $trip = fleetTripValues($item, $cDisposal);
    if (empty($trip['ok'])) {
        return [
            'ok' => false,
            'message' => $trip['message'],
            'statusCode' => intval($trip['statusCode'] ?? 400)
        ];
    }
    $iVenChartType = intval($trip['chartType']);
    $iRateChartLocID = intval($trip['locId']);
    $fromSql = fleetSqlDateTime($trip['fromTime']);
    $toSql = fleetSqlDateTime($trip['toTime']);
    $iStartKm = intval($trip['startKm']);
    $iEndKm = intval($trip['endKm']);

    if (empty($vName) || empty($vMobileNo) || empty($vPickUpTime)) {
        return [
            'ok' => false,
            'message' => 'Required fields missing'
        ];
    }

    $mobileKey = trim((string)($item['mob'] ?? ''));
    if ($iGuestID == 0 && $cBookingFor == 'G') {
        if ($mobileKey !== '' && isset($guestIdByMobile[$mobileKey])) {
            $iGuestID = intval($guestIdByMobile[$mobileKey]);
        } else {
            $guestCheckSql = "SELECT iGuestID FROM guest WHERE vMobileNo = '" . db_input($vMobileNo) . "' AND cStatus = 'A'";
            $guestCheckRes = sql_query($guestCheckSql);

            if (sql_num_rows($guestCheckRes) > 0) {
                $guestRow = sql_fetch_assoc($guestCheckRes);
                $iGuestID = intval($guestRow['iGuestID']);
            } else {
                $guest_id = NextID('iGuestID', 'guest');
                $guestInsertSql = "INSERT INTO guest (iGuestID, vName, vMobileNo, dtCreated, cStatus)
                                   VALUES ($guest_id, '" . db_input($vName) . "', '" . db_input($vMobileNo) . "', '" . NOW . "', 'A')";
                $okGuest = sql_query($guestInsertSql);
                if (!$okGuest) {
                    return [
                        'ok' => false,
                        'message' => 'Failed to create guest record'
                    ];
                }
                $iGuestID = $guest_id;
            }
            if ($mobileKey !== '') {
                $guestIdByMobile[$mobileKey] = $iGuestID;
            }
        }
    } elseif ($iGuestID > 0 && $mobileKey !== '') {
        $guestIdByMobile[$mobileKey] = $iGuestID;
    }

    $cols = "iFleet_BookingID,vBookingCode,iBookedBy,vBookedBy, cBookingFor, iFleet_TrvPurID, iFleet_TrvTypeID, iPropertyID,
                 iFleet_BKCatID, vInstructions, vRemarks, vTravelNotes, cReturnTrip, vName, vMobileNo, iGuestID, iFStaffID,
                 iPax, iBaggage, vPickUpLocation, vPickUpTime,iOriginal_Kms,
                 vDropLocation, vLatLong_From, vLatLong_To,vLandmark, iVehicleCatID, cDisposal, tReturnTime,
                 iVendorID, iFleet_StationID, iVenChartType, iRateChartLocID, dtFromTime, dtToTime, iStartKm, iEndKm, dtAdded,iAdded_UserID,cStatus,vVendorAssignedBy,dtVendorAssigned";

    $iFleet_BookingID1 = NextID('iFleet_BookingID', 'fleet_booking');
    $vBookingCode = GenerateFleetBookingCode($iFleet_BookingID1);
    $dtAdded = NOW;

    $vReturnTimeVal = (!empty($vReturnTime)) ? "'$vReturnTime'" : "NULL";
    $vVendorAssignedBy = ($iVendorID > 0) ? $user_id : 0;
    $dtVendorAssignedVal = ($iVendorID > 0) ? "'" . db_input($dtAdded) . "'" : "NULL";

    $sql1 = "
        INSERT INTO fleet_booking ($cols)
        VALUES (
            $iFleet_BookingID1,'$vBookingCode',$iBookedBy, '" . db_input($bookedByName) . "','" . db_input($cBookingFor) . "', $iFleet_TrvPurID, $iFleet_TrvTypeID, $iPropertyID,
            $iFleet_BKCatID, '" . db_input($vInstructions) . "', '" . db_input($vRemarks) . "', '" . db_input($vTravelNotes) . "', '" . db_input($cReturnTrip) . "','" . db_input($vName) . "', '" . db_input($vMobileNo) . "', $iGuestID, $iFStaffID,
            $iPax, $iBaggage, '" . db_input($vPickUpLocation) . "', '" . db_input($vPickUpTime) . "', $distance,
            '" . db_input($vDropLocation) . "', '" . db_input($vLatLong_From) . "', '" . db_input($vLatLong_To) . "', '" . db_input($vLandmark) . "', $iVehicleCatID, '" . db_input($cDisposal) . "', $vReturnTimeVal,
            $iVendorID, $iFleet_StationID, $iVenChartType, $iRateChartLocID, $fromSql, $toSql, $iStartKm, $iEndKm, '" . db_input($dtAdded) . "',$user_id,'A',$vVendorAssignedBy,$dtVendorAssignedVal
        )";

    $ok1 = sql_query($sql1);
    if (!$ok1) {
        return [
            'ok' => false,
            'message' => 'Failed to add booking',
            'query' => $sql1
        ];
    }

    $date = date('d/m/Y', strtotime($vPickUpTime));
    $pickup_time = !empty($vPickUpTime) ? date('H:i', strtotime($vPickUpTime)) : '';
    SendConfirmationMessage($vMobileNo, db_input($vName), $vPickUpLocation, $date, $vDropLocation, $pickup_time);
    sql_query("insert fleet_communication(cType, vCode,vMobile, cMode, dtCreated, iUserAdded) VALUES('C', '+91', '$vMobileNo', 'WA','$dtAdded',$user_id)");

    LogBookingCreated($iFleet_BookingID1, $vName, $user_id);
    queueFleetBookingDatText($iFleet_BookingID1, $user_id, 'created the booking');
    $createFields = [];
    $createNew = [];
    if ($iVendorID > 0) {
        $createFields[] = ['col' => 'iVendorID', 'label' => 'vendor', 'lookup' => 'vendor'];
        $createNew['iVendorID'] = $iVendorID;
    }
    if ($iFleet_StationID > 0) {
        $createFields[] = ['col' => 'iFleet_StationID', 'label' => 'station', 'lookup' => 'station'];
        $createNew['iFleet_StationID'] = $iFleet_StationID;
    }
    if (!empty($createFields)) {
        queueFleetBookingDatChanges($iFleet_BookingID1, $user_id, [], $createNew, $createFields);
    }

    return [
        'ok' => true,
        'bookingId' => $iFleet_BookingID1,
        'chartType' => $iVenChartType,
        'rateChartLocID' => $iRateChartLocID
    ];
}

switch ($mode) {

    // ===================== CASE: LIST =====================
    case 'LIST':
        // $FLEET_BOOKED_BY = GetXArrFromYID("SELECT iUserID, vName from users where cStatus='A' ORDER BY vName", "3");
        $BOOKING_CAT = GetXArrFromYID("SELECT iFleet_BkCatID, vName from fleet_bookingcategory where cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_PURPOSE = GetXArrFromYID("SELECT iFleet_TrvPurID, vName from fleet_travelpurpose where cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_TYPE = sql_query("SELECT iFleet_TrvTypeID, iFleet_TrvPurID, vName from fleet_traveltype where cStatus='A' ORDER BY iRank", "TRAVEL_TYPE");
        $PROPERTY_ARR = GetXArrFromYID("SELECT iPropertyID, vName from property where cStatus='A' ORDER BY iRank", "3");
        $MAX_PAX = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_BK_MAX_PAX'");
        $MAX_BAG = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_BK_MAX_BAG'");
        $VEH_CAT = GetXArrFromYID("SELECT iVCatID, vName from vehicle_category where cStatus='A' AND cType IN ('B','F') ORDER BY iRank", "3");
        // $STAFF_CAT = GetXArrFromYID("SELECT iVCatID, vName from vehicle_category where cStatus='A' AND cType IN ('B','F') ORDER BY iRank", "3");
        $STAFF_DEPT = GetXArrFromYID("SELECT iDepartmentID, vName from department where cStatus='A' ORDER BY iRank", "3");
        $STAFF_ARR = sql_query("SELECT iFStaffID, vName, iDepartmentID, vMobile, iUserID from fleet_staff where cStatus='A' ORDER BY vName");
        $GUEST_ARR = sql_query("SELECT iGuestID, vName, vMobileNo from guest where cStatus='A' ORDER BY vName");

        $bookedForOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForOpt[] = ['id' => $id, 'name' => $name];
        }
        // $bookedByOpt = [['id' => 0, 'name' => 'Choose']];
        // foreach ($FLEET_BOOKED_BY as $id => $name) {
        //     $bookedByOpt[] = ['id' => $id, 'name' => $name];
        // }
        $bookingCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($BOOKING_CAT as $id => $name) {
            $bookingCatOpt[] = ['id' => intval($id), 'name' => $name];
        }
        // $travelPurposeOpt  = [['id' => 0, 'name' => 'Choose']];
        // foreach ($TRAVEL_PURPOSE as $id => $name) {
        //     $travelPurposeOpt[] = ['id' => intval($id), 'name' => $name];
        // }
        // $travelTypeOpt   = [['id' => 0, 'name' => 'Choose']];
        // while ($row = sql_fetch_assoc($TRAVEL_TYPE)) {
        //     $travelTypeOpt[] = ['id' => intval($row['iFleet_TrvTypeID']), 'name' => $row['vName'], 'purposeId' => intval($row['iFleet_TrvPurID'])];
        // }
        // Build merged Travel Purpose & Type array
        $travelPurposeTypeOpt = [];

        // First initialize purpose groups
        foreach ($TRAVEL_PURPOSE as $id => $name) {
            $travelPurposeTypeOpt[$id] = [
                'id' => intval($id),
                'name' => $name,
                'types' => []
            ];
        }

        while ($row = sql_fetch_assoc($TRAVEL_TYPE)) {
            $purposeId = intval($row['iFleet_TrvPurID']);
            if (isset($travelPurposeTypeOpt[$purposeId])) {
                $travelPurposeTypeOpt[$purposeId]['types'][] = [
                    'id' => intval($row['iFleet_TrvTypeID']),
                    'name' => $row['vName']
                ];
            }
        }

        // Reset array keys (remove gaps)
        $travelPurposeTypeOpt = array_values($travelPurposeTypeOpt);

        $propertyOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($PROPERTY_ARR as $id => $name) {
            $propertyOpt[] = ['id' => intval($id), 'name' => $name];
        }
        // Extract numeric values (assuming $MAX_PAX and $MAX_BAG return associative array)
        // $maxPaxValue = $MAX_PAX;
        // $maxBagValue = $MAX_BAG;

        // Create arrays 0 to max values (or at least 0 if no limit)
        $paxOpt = ($MAX_PAX > 0) ? range(1, intval($MAX_PAX)) : [0];
        $baggageOpt = ($MAX_BAG > 0) ? range(0, intval($MAX_BAG)) : [0];

        $vehiCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($VEH_CAT as $id => $name) {
            $vehiCatOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $tripTypeArr = [];
        foreach ($FLEET_TRAVEL_TYPE as $id => $name) {
            $tripTypeArr[] = ['id' => intval($id), 'name' => $name];
        }
        $staffDeptOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($STAFF_DEPT as $id => $name) {
            $staffDeptOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $staffOpt = [];
        $STAFF_MAP = [];
        while ($row = sql_fetch_assoc($STAFF_ARR)) {
            $staffId = intval($row['iFStaffID']);
            $staffUserID = intval($row['iUserID'] ?? 0);
            $isLoggedin = ($staffUserID > 0 && $staffUserID == $user_id);

            $STAFF_MAP[$staffId] = [
                'name' => $row['vName'],
                'departmentId' => intval($row['iDepartmentID'])
            ];

            $staffOpt[] = [
                'id' => $staffId,
                'name' => $row['vName'],
                'mobile' => $row['vMobile'],
                'departmentId' => intval($row['iDepartmentID']),
                'isLoggedin' => $isLoggedin
            ];
        }
        $VENDOR_ARR = GetXArrFromYID("SELECT iVendorID, vName from vendor ORDER BY vName", "3");
        $VEH_CAT_ALL = GetXArrFromYID("SELECT iVCatID, vName from vehicle_category where cStatus='A' ORDER BY iRank", "3");
        $DRIVER_MAP = [];
        $driverRes = sql_query("SELECT iDriverID, vName, vMobileNum, iType from driver where cStatus = 'A'");
        while ($drow = sql_fetch_assoc($driverRes)) {
            $DRIVER_MAP[intval($drow['iDriverID'])] = $drow;
        }
        $VEHICLE_MAP = [];
        $vehicleRes = sql_query("SELECT iVehicleID, vRnum, iCatID from vehicle where cStatus = 'A'");
        while ($vrow = sql_fetch_assoc($vehicleRes)) {
            $VEHICLE_MAP[intval($vrow['iVehicleID'])] = $vrow;
        }
        $guestOpts = [];
        while ($row = sql_fetch_assoc($GUEST_ARR)) {
            $guestOpts[] = [
                'id' => intval($row['iGuestID']),
                'name' => $row['vName'],
                'mobile' => $row['vMobileNo']
            ];
        }

        $filterTripStatus = $_REQUEST['filterTripStatus'] ?? '';
        $filterBookedFor = $_REQUEST['filterBookedFor'] ?? '';
        $filterTripType = $_REQUEST['filterTripType'] ?? '';
        $filterVehicleCategory = intval($_REQUEST['filterVehicleCategory'] ?? 0);
        $filterFromDateTime = $_REQUEST['fromDateTime'] ?? '';
        $filterToDateTime = $_REQUEST['toDateTime'] ?? '';
        $filterBookedBy = intval($_REQUEST['filterBookedBy'] ?? 0);
        $filterGuest = intval($_REQUEST['filterGuest'] ?? 0);
        $sourceType = strtolower(trim($_REQUEST['sourceType'] ?? ''));

        // Create filter option arrays
        $tripStatusFilterOpt = [['id' => '0', 'name' => 'Select All']];
        foreach ($FLEET_TRIP_STATUS as $id => $name) {
            $tripStatusFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $bookedForFilterOpt = [['id' => '', 'name' => 'All']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $tripTypeFilterOpt = [
            ['id' => '', 'name' => 'All'],
            ['id' => 'Assigned', 'name' => 'Assigned'],
            ['id' => 'Unassigned', 'name' => 'Unassigned'],
             ['id' => 'VendorAssigned', 'name' => 'Vendor Assigned'],
            ['id' => 'Delayed', 'name' => 'Delayed'],
            ['id' => 'Cancelled', 'name' => 'Cancelled']
        ];

        $sourceTypeOpt = [
            ['id' => 'all', 'name' => 'All'],
            ['id' => 'self', 'name' => 'Self'],
            ['id' => 'vendor', 'name' => 'Vendor'],
        ];

        $vehicleCategoryFilterOpt = [['id' => 0, 'name' => 'All']];
        foreach ($VEH_CAT as $id => $name) {
            $vehicleCategoryFilterOpt[] = ['id' => intval($id), 'name' => $name];
        }

        $optArr = [
            "bookedForOpt" => $bookedForOpt,
            // "bookedByOpt" => $bookedByOpt,
            "bookingCatOpt" => $bookingCatOpt,
            "travelPurposeOpt" => $travelPurposeTypeOpt,
            "propertyOpt" => $propertyOpt,
            "paxOpt" => $paxOpt,
            "baggageOpt" => $baggageOpt,
            "vehiCatOpt" => $vehiCatOpt,
            "tripTypeArr" => $tripTypeArr,
            "staffDeptOpt" => $staffDeptOpt,
            "staffOpt" => $staffOpt,
            "guestOpts" => $guestOpts,
            "tripStatusFilterOpt" => $tripStatusFilterOpt,
            "bookedForFilterOpt" => $bookedForFilterOpt,
            "tripTypeFilterOpt" => $tripTypeFilterOpt,
            "vehicleCategoryFilterOpt" => $vehicleCategoryFilterOpt,
            "staffFilterOpt" => array_merge([['id' => 0, 'name' => 'All']], array_map(function ($staff) {
                return ['id' => $staff['id'], 'name' => $staff['name']];
            }, $staffOpt)),
            "guestFilterOpt" => array_merge([['id' => 0, 'name' => 'All']], array_map(function ($guest) {
                return ['id' => $guest['id'], 'name' => $guest['name']];
            }, $guestOpts)),
            "sourceTypeOpt" => $sourceTypeOpt
        ];


        $whereClause = "fb.cStatus != 'X'";

     
        $userSpecificAccess = checkUserModuleAccess($user_id, 'FLEET_USER_SPECIFIC_REQ');

        if ($userSpecificAccess) {
            $whereClause .= " AND fb.iAdded_UserID = $user_id";
        }

        $vendorID = getVendorIDForUser($user_id);
        if ($vendorID > 0) {
            $whereClause .= " AND fb.iVendorID = $vendorID";
            $userStations = getVendorUserStations($user_id);
            if (!empty($userStations)) {
                $whereClause .= " AND fb.iFleet_StationID IN (" . implode(',', $userStations) . ")";
            }
        }

        if ($sourceType === 'vendor') {
            $whereClause .= " AND IFNULL(fb.iVendorID, 0) > 0";
        } elseif ($sourceType === 'self') {
            $whereClause .= " AND IFNULL(fb.iVendorID, 0) = 0";
        }

        $staffReqAccess = checkUserModuleAccess($user_id, 'FLEET_STAFF_REQ');
        $guestReqAccess = checkUserModuleAccess($user_id, 'FLEET_GUEST_REQ');
        if ($staffReqAccess && !$guestReqAccess) {
            $whereClause .= " AND fb.cBookingFor = 'S'";
        } else if (!$staffReqAccess && $guestReqAccess) {
            $whereClause .= " AND fb.cBookingFor = 'G'";
        } else if (!$staffReqAccess && !$guestReqAccess) {
            $whereClause .= " AND fb.cBookingFor = ''";
        }

        if (checkUserModuleAccess($user_id, 'AIRPORT_TRANSFER_REQ')) {
            $whereClause .= " AND fb.iFleet_TrvPurID = 2";
        }
        if (!is_array($filterTripStatus)) {
            $filterTripStatus = explode(',', $filterTripStatus);
        }

        $filterTripStatus = array_filter(array_map('trim', $filterTripStatus));

        if (!empty($filterTripStatus)) {

            if (in_array('0', $filterTripStatus)) {
                $filterTripStatus = array_keys($FLEET_TRIP_STATUS);
            }

            $tripStatusArr = [];
            foreach ($filterTripStatus as $status) {
                $tripStatusArr[] = "'" . db_input($status) . "'";
            }

            if (!empty($tripStatusArr)) {
                $whereClause .= " AND fb.cType IN (" . implode(",", $tripStatusArr) . ")";
            }
        }


        if (!empty($filterBookedFor)) {
            $whereClause .= " AND fb.cBookingFor = '" . db_input($filterBookedFor) . "'";
        }

        if ($filterVehicleCategory > 0) {
            $whereClause .= " AND fb.iVehicleCatID = " . intval($filterVehicleCategory);
        }

        // Apply staff filter (booked by)
        if ($filterBookedBy > 0) {
            $whereClause .= " AND fb.iBookedBy = " . intval($filterBookedBy);
        }

        // Apply guest filter
        if ($filterGuest > 0) {
            $whereClause .= " AND fb.iGuestID = " . intval($filterGuest);
        }

        // Apply datetime filters based on pickup datetime
        if (!empty($filterFromDateTime)) {
            $whereClause .= " AND fb.vPickUpTime >= '" . db_input($filterFromDateTime) . "'";
        }

        if (!empty($filterToDateTime)) {
            $whereClause .= " AND fb.vPickUpTime <= '" . db_input($filterToDateTime) . "'";
        }

        $bookingSql = "
            SELECT 
                fb.iFleet_BookingID,
                fb.vName,
                fb.vMobileNo,
                fb.cBookingFor,
                fb.vPickUpLocation,
                fb.vDropLocation,
                fb.vPickUpTime,
                fb.iPax,
                fb.iBaggage,
                fb.vBookingCode,
                fb.iBookedBy,
                fb.vBookedBy,
                fb.iDriverID,
                fb.iVehicleID,
                fb.iVendorID,
                fb.iAdded_UserID,
                fb.iFleet_BKCatID,
                fb.iPropertyID,
                fb.iVehicleCatID,
                fb.iFleet_StationID,
                fb.iFStaffID,
                fb.iGuestID,
                fb.cType as tripStatus,
                fb.cStatus as bookingStatus,
                fb.cDisposal
            FROM fleet_booking fb
            WHERE $whereClause
            ORDER BY 
                CASE 
                    WHEN fb.cType IN ('G', 'P', 'R', 'S') THEN 0 
                    ELSE 1 
                END,
                fb.vPickUpTime ASC
        ";

        $bookingRes = sql_query($bookingSql);
        $bookingRows = [];
        $bookingIds = [];
        while ($row = sql_fetch_assoc($bookingRes)) {
            $bookingID = intval($row['iFleet_BookingID']);
            $bookingRows[] = $row;
            $bookingIds[] = $bookingID;
        }

        $logTimes = [];
        if (!empty($bookingIds)) {
            $idList = implode(',', $bookingIds);
            $logSql = "
                SELECT iFleet_BookingID, cRefType, dtAdded
                FROM fleet_booking_log
                WHERE iFleet_BookingID IN ($idList)
                  AND cRefType IN ('S', 'C')
                ORDER BY dtAdded ASC
            ";
            $logRes = sql_query($logSql);
            while ($logRow = sql_fetch_assoc($logRes)) {
                $bid = intval($logRow['iFleet_BookingID']);
                if (!isset($logTimes[$bid])) {
                    $logTimes[$bid] = ['S' => '', 'C' => ''];
                }
                if ($logRow['cRefType'] === 'S' && $logTimes[$bid]['S'] === '') {
                    $logTimes[$bid]['S'] = $logRow['dtAdded'];
                }
                if ($logRow['cRefType'] === 'C') {
                    $logTimes[$bid]['C'] = $logRow['dtAdded'];
                }
            }
        }

        $rowData = [];
        $cancelModule = checkUserModuleAccess($user_id, 'FLEET_REQUEST_CANCEL');
        $currentTime = date('Y-m-d H:i:s');

        foreach ($bookingRows as $row) {
            $bookingID = intval($row['iFleet_BookingID']);
            $driverId = intval($row['iDriverID'] ?? 0);
            $vehicleId = intval($row['iVehicleID'] ?? 0);
            $vendorId = intval($row['iVendorID'] ?? 0);
            $propertyId = intval($row['iPropertyID'] ?? 0);
            $vehicleCatId = intval($row['iVehicleCatID'] ?? 0);
            $bookedById = intval($row['iBookedBy'] ?? 0);
            $staffId = intval($row['iFStaffID'] ?? 0);

            $driver = $DRIVER_MAP[$driverId] ?? [];
            $driverTypeID = intval($driver['iType'] ?? 0);
            $driverTypeName = isset($VEHICLE_DRIVER_TYPE[$driverTypeID]) ? $VEHICLE_DRIVER_TYPE[$driverTypeID] : '';

            $vehicle = $VEHICLE_MAP[$vehicleId] ?? [];
            $vehicleRegNo = $vehicle['vRnum'] ?? '';
            $assignedVehicleCatId = intval($vehicle['iCatID'] ?? 0);
            $assignedVehicleCategoryName = isset($VEH_CAT_ALL[$assignedVehicleCatId]) ? $VEH_CAT_ALL[$assignedVehicleCatId] : '';

            $vehicleDetails = '';
            if (!empty($vehicleRegNo)) {
                $vehicleDetails = db_output2($vehicleRegNo);
                if (!empty($assignedVehicleCategoryName)) {
                    $vehicleDetails .= ' (' . db_output2($assignedVehicleCategoryName) . ')';
                }
            }

            $tripStatusCode = $row['tripStatus'] ?? 'N';
            $tripStatusName = isset($FLEET_TRIP_STATUS[$tripStatusCode]) ? $FLEET_TRIP_STATUS[$tripStatusCode] : 'Not started';

            $startRaw = $logTimes[$bookingID]['S'] ?? '';
            $endRaw = $logTimes[$bookingID]['C'] ?? '';
            $startTime = !empty($startRaw) ? date('d-m-Y H:i', strtotime($startRaw)) : '';
            $endTime = !empty($endRaw) ? date('d-m-Y H:i', strtotime($endRaw)) : '';

            $disposalFlag = strtoupper(trim((string)($row['cDisposal'] ?? 'N')));
            $isDisposal = in_array($disposalFlag, ['Y', '1', 'YES', 'TRUE'], true);
            $hasStarted = in_array($tripStatusCode, ['S', 'G', 'P', 'R', 'C'], true);
            if ($isDisposal) {
                $isTrip = ($tripStatusCode === 'C') ? 'T' : 'D';
            } else {
                $isTrip = $hasStarted ? 'T' : 'R';
            }

            $tripType = 'Unassigned';
            $hasVehicle = $vehicleId > 0;
            $hasDriver = $driverId > 0;
            $hasVendor = $vendorId > 0;
            $pickupTime = $row['vPickUpTime'] ?? '';
            $bookingStatus = $row['bookingStatus'] ?? '';

            if ($bookingStatus == 'C') {
                $tripType = 'Cancelled';
            } else if ($hasVehicle && $hasDriver) {
                $tripType = 'Assigned';
            } else if ($hasVendor && !$hasVehicle && !$hasDriver) {
                $tripType = 'VendorAssigned';
            } else if (!$hasVehicle && !$hasDriver) {
                if (!empty($pickupTime) && strtotime($pickupTime) < strtotime($currentTime) && $tripStatusCode == 'N') {
                    $tripType = 'Delayed';
                } else {
                    $tripType = 'Unassigned';
                }
            } else {
                $tripType = 'Unassigned';
            }

            $isOwner = intval($row['iAdded_UserID']) == $user_id;
            $notCancelled = $row['bookingStatus'] != 'C';
            $canCancel = ($cancelModule || $isOwner || $notCancelled);

            $bookedByName = '';
            if ($bookedById > 0) {
                $bookedByName = db_output2($STAFF_MAP[$bookedById]['name'] ?? '');
            }
            $instructionsBy = db_output2($row['vBookedBy'] ?? '');
            $vehicleCatName = isset($VEH_CAT[$vehicleCatId]) ? $VEH_CAT[$vehicleCatId] : (isset($VEH_CAT_ALL[$vehicleCatId]) ? $VEH_CAT_ALL[$vehicleCatId] : '');
            $vendorName = isset($VENDOR_ARR[$vendorId]) ? $VENDOR_ARR[$vendorId] : '';
            $departmentId = intval($STAFF_MAP[$staffId]['departmentId'] ?? 0);

            $rowDataItem = [
                'id' => $bookingID,
                'bookingCode' => (!empty($row['vBookingCode'])) ? db_output2($row['vBookingCode']) : 'N/A',
                'fullName' => db_output2($row['vName'] ?? ''),
                'phone' => maskMobileNumber($row['vMobileNo']),
                'from' => strtolower($row['cBookingFor'] ?? ''),
                'location' => db_output2($row['vPickUpLocation'] ?? ''),
                'destination' => db_output2($row['vDropLocation'] ?? ''),
                'pickupDate' => !empty($row['vPickUpTime']) ? date('d-m-Y', strtotime($row['vPickUpTime'])) : '',
                'pickupTime' => !empty($row['vPickUpTime']) ? date('H:i', strtotime($row['vPickUpTime'])) : '',
                'tripStatus' => $tripStatusCode,
                'tripStatusText' => $tripStatusName,
                'tripType' => $tripType,
                'cType' => $tripStatusCode,
                'startTime' => $startTime,
                'endTime' => $endTime,
                'paxs' => strval($row['iPax'] ?? '0'),
                'bags' => strval($row['iBaggage'] ?? '0'),
                'bookedBy' => $bookedByName,
                'instructionsBy' => $instructionsBy,
                'pickupByName' => db_output2($driver['vName'] ?? ''),
                'pickupByPhone' => db_output2($driver['vMobileNum'] ?? ''),
                'pickupByType' => $driverTypeName,
                'vehicleDetails' => $vehicleDetails,
                'vehicleType' => db_output2($vehicleCatName),
                'vendorName' => db_output2($vendorName),
                'isTrip' => $isTrip,
                'canCancel' => $canCancel,
                'bookedById' => $bookedById,
                'bookedFor' => $row['cBookingFor'] ?? '',
                'bookingCat' => intval($row['iFleet_BKCatID'] ?? 0),
                'property' => $propertyId,
                'mob' => db_output2($row['vMobileNo'] ?? ''),
                'vehiCat' => $vehicleCatId,
                'vendorID' => $vendorId,
                'stationID' => intval($row['iFleet_StationID'] ?? 0),
                'department' => $departmentId,
                'staffID' => $staffId,
                'guestID' => intval($row['iGuestID'] ?? 0)
            ];

            if (!empty($filterTripType) && $tripType !== $filterTripType) {
                continue;
            }

            $rowData[] = $rowDataItem;
        }

        $countSql = "
            SELECT 
                COUNT(*) as total_requests,
                SUM(CASE WHEN fb.cType = 'N' THEN 1 ELSE 0 END) as unattended_requests,
                SUM(CASE 
                    WHEN fb.vPickUpTime > NOW() 
                    AND fb.cType NOT IN ('C', 'X') 
                    AND fb.cStatus != 'C' 
                    THEN 1 ELSE 0 
                END) as upcoming_requests,
                SUM(CASE 
                    WHEN fb.cType IN ('S', 'G', 'P', 'R') 
                    THEN 1 ELSE 0 
                END) as ongoing_requests
            FROM fleet_booking fb
            WHERE $whereClause
        ";

        $countRes = sql_query($countSql);
        $requestCounts = [
            'total_requests' => 0,
            'unattended_requests' => 0,
            'upcoming_requests' => 0,
            'ongoing_requests' => 0
        ];

        if (sql_num_rows($countRes) > 0) {
            $countRow = sql_fetch_assoc($countRes);
            $requestCounts = [
                'total_requests' => intval($countRow['total_requests']),
                'unattended_requests' => intval($countRow['unattended_requests']),
                'upcoming_requests' => intval($countRow['upcoming_requests']),
                'ongoing_requests' => intval($countRow['ongoing_requests'])
            ];
        }

        echo json_encode([
            "data" => [
                "rowData" => $rowData,
                "optArr" => $optArr,
                "counts" => $requestCounts
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: ADD =====================
    case 'ADD_BOOKING':
        $bookingItems = getAddBookingItems($request);
        $guestIdByMobile = [];
        $createdBookings = [];
        $errors = [];

        foreach ($bookingItems as $idx => $bookingItem) {
            $result = addFleetBookingItem($bookingItem, $user_id, $guestIdByMobile);
            if (!empty($result['ok'])) {
                $createdBookings[] = [
                    'bookingId' => intval($result['bookingId']),
                    'chartType' => intval($result['chartType'] ?? 0),
                    'rateChartLocID' => intval($result['rateChartLocID'] ?? 0)
                ];
            } else {
                $errors[] = [
                    'index' => intval($idx),
                    'message' => $result['message'] ?? 'Failed to add booking',
                    'statusCode' => intval($result['statusCode'] ?? 0)
                ];
            }
        }

        if (empty($createdBookings)) {
            $firstError = $errors[0]['message'] ?? 'Failed to add booking';
            $statusCode = intval($errors[0]['statusCode'] ?? 0);
            if ($statusCode <= 0) {
                $statusCode = ($firstError === 'Required fields missing') ? 401 : 500;
            }
            echo json_encode([
                "error" => [
                    "message" => $firstError,
                    "errors" => $errors
                ],
                "statusCode" => $statusCode
            ]);
            exit;
        }

        $count = count($createdBookings);
        $createdBookingIds = array_column($createdBookings, 'bookingId');
        echo json_encode([
            "data" => [
                "message" => $count > 1 ? "Bookings added successfully" : "Booking added successfully",
                "bookingId" => $createdBookings[0]['bookingId'],
                "bookingIds" => $createdBookingIds,
                "chartType" => $createdBookings[0]['chartType'],
                "rateChartLocID" => $createdBookings[0]['rateChartLocID'],
                "bookings" => $createdBookings
            ],
            "statusCode" => 200
        ]);

        break;
    // ===================== CASE: GET_PASSANGER_REQUESTS =====================
    case 'GET_PASSENGER_REQUESTS':
        $vMobileNo = trim($_REQUEST['mobileNo'] ?? '');

        if ($vMobileNo === '') {
            echo json_encode([
                "error" => [
                    "message" => "mobileNo missing or invalid"
                ],
                "statusCode" => 400
            ]);
            exit;
        }

        $vMobileNoSafe = db_input($vMobileNo);

        $passengerSql = "SELECT
                fb.iFleet_BookingID,
                fb.vBookingCode,
                fb.vPickUpLocation,
                fb.vDropLocation,
                fb.vPickUpTime,
                fb.vBookedBy,
                fb.iBookedBy,
                fb.dtAdded,
                s.vName AS bookedByStaffName
            FROM fleet_booking fb
            LEFT JOIN fleet_staff s ON fb.iBookedBy = s.iFStaffID
            LEFT JOIN guest g ON fb.iGuestID = g.iGuestID AND g.cStatus != 'X'
            WHERE fb.cStatus != 'X'
              AND (
                fb.vMobileNo = '$vMobileNoSafe'
                OR g.vMobileNo = '$vMobileNoSafe'
              )
            ORDER BY fb.dtAdded DESC";

        $passengerRes = sql_query($passengerSql);
        $requests = [];

        if ($passengerRes) {
            while ($row = sql_fetch_assoc($passengerRes)) {
                $bookedBy = trim(db_output2($row['vBookedBy'] ?? ''));
                if ($bookedBy === '' && intval($row['iBookedBy'] ?? 0) > 0) {
                    $bookedBy = db_output2($row['bookedByStaffName'] ?? '');
                }

                $pickupTime = $row['vPickUpTime'] ?? '';
                $tripdt = '';
                if (!empty($pickupTime) && strtotime($pickupTime) !== false) {
                    $tripdt = date('d/m/Y', strtotime($pickupTime)) . ' at ' . date('H:i', strtotime($pickupTime));
                }

                $requests[] = [
                    'requestId' => intval($row['iFleet_BookingID']),
                    'code' => db_output2($row['vBookingCode'] ?? ''),
                    'from' => db_output2($row['vPickUpLocation'] ?? ''),
                    'to' => db_output2($row['vDropLocation'] ?? ''),
                    'bookedBy' => $bookedBy,
                    'dtAdded' => $row['dtAdded'] ?? '',
                    'tripdt' => $tripdt
                ];
            }
        }

        echo json_encode([
            "data" => [
                "requests" => $requests
            ],
            "statusCode" => 200
        ]);
        break;
    // ===================== CASE: EDIT_BOOKING =====================
    case 'EDIT_BOOKING':

        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);

        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "bookingId missing or invalid"],
                "statusCode" => 400
            ]);
            exit;
        }

        $bookingSql = "SELECT * FROM fleet_booking 
                   WHERE iFleet_BookingID = $iFleet_BookingID 
                   AND cStatus!='X' LIMIT 1";

        $bookingRes = sql_query($bookingSql);

        if (sql_num_rows($bookingRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found"],
                "statusCode" => 404
            ]);
            exit;
        }

        $booking = sql_fetch_assoc($bookingRes);


        $STAFF_DEPT_ARR = GetXArrFromYID(
            "SELECT iDepartmentID, iFStaffID FROM fleet_staff WHERE cStatus='A'",
            "3"
        );

        $pickUpLatLng = explode(',', $booking['vLatLong_From'] ?? '');
        $dropLatLng = explode(',', $booking['vLatLong_To'] ?? '');

        $response = [
            "bookingId" => intval($booking['iFleet_BookingID']),
            "bookedBy" => intval($booking['iBookedBy']),
            "bookedByName" => db_output2($booking['vBookedBy']),
            "instructionsBy" => db_output2($booking['vBookedBy']),
            "bookedFor" => $booking['cBookingFor'],
            "travelPurpose" => intval($booking['iFleet_TrvPurID']),
            "travelType" => intval($booking['iFleet_TrvTypeID']),
            "bookingCat" => intval($booking['iFleet_BKCatID']),
            "property" => intval($booking['iPropertyID']),
            "name" => db_output2($booking['vName']),
            "mob" => $booking['vMobileNo'],
            "pax" => intval($booking['iPax']),
            "baggage" => intval($booking['iBaggage']),
            "pickUpLoc" => [
                'lat' => !empty(trim($pickUpLatLng[0] ?? '')) ? floatval($pickUpLatLng[0]) : null,
                'lng' => !empty(trim($pickUpLatLng[1] ?? '')) ? floatval($pickUpLatLng[1]) : null,
                'loc' => db_output2($booking['vPickUpLocation'])
            ],
            "dropLoc" => [
                'lat' => !empty(trim($dropLatLng[0] ?? '')) ? floatval($dropLatLng[0]) : null,
                'lng' => !empty(trim($dropLatLng[1] ?? '')) ? floatval($dropLatLng[1]) : null,
                'loc' => db_output2($booking['vDropLocation'])
            ],
            "fromLoc" => intval($booking['iFleet_LocationID_From']),
            "toLoc" => intval($booking['iFleet_LocationID_To']),
            "landMark" => db_output2($booking['vLandmark']),
            "pickUpDateTime" => $booking['vPickUpTime'],
            "returnTime" => ($booking['tReturnTime'] ?? null),
            "vehiCat" => intval($booking['iVehicleCatID']),
            "intruc" => db_output2($booking['vInstructions']),
            "remarks" => db_output2($booking['vRemarks']),
            "travelNotes" => db_output2($booking['vTravelNotes'] ?? ''),
            "returnTrip" => (strtoupper(trim((string)($booking['cReturnTrip'] ?? 'N'))) === 'Y') ? 'Y' : 'N',
            "guestID" => intval($booking['iGuestID']),
            "staffID" => intval($booking['iFStaffID']),
            "staff_dept" => isset($STAFF_DEPT_ARR[intval($booking['iFStaffID'])])
                ? $STAFF_DEPT_ARR[intval($booking['iFStaffID'])]
                : 0,
            "disposal" => $booking['cDisposal'] ?? 'N',
            "vendorID" => intval($booking['iVendorID'] ?? 0),
            "stationID" => intval($booking['iFleet_StationID'] ?? 0),
            "chartType" => intval($booking['iVenChartType'] ?? 0),
            "rateChartLocID" => intval($booking['iRateChartLocID'] ?? 0),
            "fromTime" => fleetTripDateTime($booking['dtFromTime'] ?? ''),
            "toTime" => fleetTripDateTime($booking['dtToTime'] ?? ''),
            "startKm" => intval($booking['iStartKm'] ?? 0),
            "endKm" => intval($booking['iEndKm'] ?? 0),
            "dtAdded" => $booking['dtAdded'],
            "addedUserId" => intval($booking['iAdded_UserID']),
            "appReqID" => intval($booking['iAppReqID'] ?? 0),
            "lockNameMobile" => intval($booking['iAppReqID'] ?? 0) > 0
        ];


        $BOOKING_CAT = GetXArrFromYID("SELECT iFleet_BkCatID,vName FROM fleet_bookingcategory WHERE cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_PURPOSE = GetXArrFromYID("SELECT iFleet_TrvPurID,vName FROM fleet_travelpurpose WHERE cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_TYPE = sql_query("SELECT iFleet_TrvTypeID,iFleet_TrvPurID,vName FROM fleet_traveltype WHERE cStatus='A' ORDER BY iRank");
        $PROPERTY_ARR = sql_query("SELECT iPropertyID, vName,vLat,vLong from property where cStatus='A' ORDER BY iRank");
        $VEH_CAT = GetXArrFromYID("SELECT iVCatID,vName FROM vehicle_category WHERE cStatus='A' AND cType IN('B','F') ORDER BY iRank", "3");
        $STAFF_DEPT = GetXArrFromYID("SELECT iDepartmentID,vName FROM department WHERE cStatus='A' ORDER BY iRank", "3");

        $MAX_PAX = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode='FT_BK_MAX_PAX'");
        $MAX_BAG = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode='FT_BK_MAX_BAG'");

        $STAFF_ARR = sql_query("SELECT iFStaffID,vName,iDepartmentID,vMobile,iUserID FROM fleet_staff WHERE cStatus='A' ORDER BY vName");
        $GUEST_ARR = sql_query("SELECT iGuestID,vName,vMobileNo FROM guest WHERE cStatus='A' ORDER BY vName");
        $LOC_ARR = GetXArrFromYID("SELECT iFleet_LocationID, vName from fleet_location where cStatus='A' ORDER BY iRank", "3");
        $bookedForOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForOpt[] = ['id' => $id, 'name' => $name];
        }

        $bookingCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($BOOKING_CAT as $id => $name) {
            $bookingCatOpt[] = ['id' => intval($id), 'name' => $name];
        }

        $travelPurposeTypeOpt = [];
        foreach ($TRAVEL_PURPOSE as $id => $name) {
            $travelPurposeTypeOpt[$id] = [
                'id' => intval($id),
                'name' => $name,
                'types' => []
            ];
        }
        while ($row = sql_fetch_assoc($TRAVEL_TYPE)) {
            $pid = intval($row['iFleet_TrvPurID']);
            if (isset($travelPurposeTypeOpt[$pid])) {
                $travelPurposeTypeOpt[$pid]['types'][] = [
                    'id' => intval($row['iFleet_TrvTypeID']),
                    'name' => $row['vName']
                ];
            }
        }
        $travelPurposeTypeOpt = array_values($travelPurposeTypeOpt);

        $propertyOpt = [['id' => 0, 'name' => 'Choose', 'lat' => '', 'long' => '']];

        while ($row = sql_fetch_assoc($PROPERTY_ARR)) {
            $propertyOpt[] = [
                'id' => intval($row['iPropertyID']),
                'name' => $row['vName'],
                'lat' => $row['vLat'],
                'long' => $row['vLong'],

            ];
        }

        $paxOpt = ($MAX_PAX > 0) ? range(1, intval($MAX_PAX)) : [0];
        $baggageOpt = ($MAX_BAG > 0) ? range(0, intval($MAX_BAG)) : [0];

        $vehiCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($VEH_CAT as $id => $name) {
            $vehiCatOpt[] = ['id' => intval($id), 'name' => $name];
        }

        $tripTypeArr = [];
        foreach ($FLEET_TRAVEL_TYPE as $id => $name) {
            $tripTypeArr[] = ['id' => intval($id), 'name' => $name];
        }

        $staffDeptOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($STAFF_DEPT as $id => $name) {
            $staffDeptOpt[] = ['id' => intval($id), 'name' => $name];
        }

        $staffOpt = [];
        while ($row = sql_fetch_assoc($STAFF_ARR)) {
            $staffUserID = intval($row['iUserID'] ?? 0);
            $staffOpt[] = [
                'id' => intval($row['iFStaffID']),
                'name' => $row['vName'],
                'mobile' => $row['vMobile'],
                'departmentId' => intval($row['iDepartmentID']),
                'isLoggedin' => ($staffUserID > 0 && $staffUserID == $user_id)
            ];
        }

        $guestOpts = [];
        while ($row = sql_fetch_assoc($GUEST_ARR)) {
            $guestOpts[] = [
                'id' => intval($row['iGuestID']),
                'name' => $row['vName'],
                'mobile' => $row['vMobileNo']
            ];
        }
        $tripStatusFilterOpt = [['id' => '', 'name' => 'All']];
        foreach ($FLEET_TRIP_STATUS as $id => $name) {
            $tripStatusFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $bookedForFilterOpt = [['id' => '', 'name' => 'All']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $tripTypeFilterOpt = [
            ['id' => '', 'name' => 'All'],
            ['id' => 'Assigned', 'name' => 'Assigned'],
            ['id' => 'Unassigned', 'name' => 'Unassigned'],
            ['id' => 'Delayed', 'name' => 'Delayed'],
            ['id' => 'Cancelled', 'name' => 'Cancelled']
        ];

        $vehicleCategoryFilterOpt = [['id' => 0, 'name' => 'All']];
        foreach ($VEH_CAT as $id => $name) {
            $vehicleCategoryFilterOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $locOpts = [['id' => 0, 'name' => 'Choose']];
        foreach ($LOC_ARR as $id => $name) {
            $locOpts[] = ['id' => intval($id), 'name' => $name];
        }
        // $staffThreshold = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_STAFFREQ_THRESHOLD'");
        // $staffThreshold = intval($staffThreshold) > 0 ? intval($staffThreshold) : 0;
        $level = GetXFromYID("SELECT iLevel FROM users WHERE iUserID = $user_id");

        $staffThresholdRaw = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode = 'FT_STAFFREQ_THRESHOLD'");
        $staffThresholdArr = json_decode($staffThresholdRaw, true);
        $staffThreshold = $staffThresholdArr[$level] ?? 2;


        $fleetThresholdRaw = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode = 'FT_FLEETREQ_THRESHOLD'");
        $fleetThresholdArr = json_decode($fleetThresholdRaw, true) ?: [];

        $level = (string)(int)$level;

        $fleetThreshold = array_key_exists($level, $fleetThresholdArr)
            ? (int)$fleetThresholdArr[$level]
            : 2;

        $vendorStationOpts = getFleetVendorStationOpts();

        $optArr = [
            "bookedForOpt" => $bookedForOpt,
            "bookedByOpt" => getFleetBookedByNames(),
            "bookingCatOpt" => $bookingCatOpt,
            "travelPurposeOpt" => $travelPurposeTypeOpt,
            "propertyOpt" => $propertyOpt,
            "paxOpt" => $paxOpt,
            "baggageOpt" => $baggageOpt,
            "vehiCatOpt" => $vehiCatOpt,
            "tripTypeArr" => $tripTypeArr,
            "staffDeptOpt" => $staffDeptOpt,
            "staffOpt" => $staffOpt,
            "guestOpts" => $guestOpts,
            "tripStatusFilterOpt" => $tripStatusFilterOpt,
            "bookedForFilterOpt" => $bookedForFilterOpt,
            "tripTypeFilterOpt" => $tripTypeFilterOpt,
            "vehicleCategoryFilterOpt" => $vehicleCategoryFilterOpt,
            "locOpts" => $locOpts,
            "rateChartLocations" => fleetRateChartLocations(),
            "stationVendorOpt" => $vendorStationOpts['stationVendorOpt'],
            "vendorOpt" => $vendorStationOpts['vendorOpt']
        ];

        echo json_encode([
            "data" => [
                "booking" => $response,
                "optArr" => $optArr,
                "fleetThreshold" => $fleetThreshold,
                "staffThreshold" => $staffThreshold
            ],
            "statusCode" => 200
        ]);
        break;


    // ===================== CASE: UPDATE_BOOKING  =====================
    case 'UPDATE_BOOKING':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "bookingId missing or invalid"],
                "statusCode" => 400
            ]);
            exit;
        }

        $cBookingFor = db_input($_REQUEST['bookedFor'] ?? '');
        $iBookedBy = db_input($_REQUEST['bookedBy'] ?? '');
        $bookedByName = db_input($_REQUEST['bookedByName'] ?? '');
        // if ($iBookedBy > 0) {
        //     $bookedByName = '';
        // }
        $iFleet_TrvPurID = intval($_REQUEST['travelPurpose'] ?? 0);
        $iFleet_TrvTypeID = intval($_REQUEST['travelType'] ?? 0);
        $iFleet_BKCatID = intval($_REQUEST['bookingCat'] ?? 0);
        $iPropertyID = intval($_REQUEST['property'] ?? 0);

        $vName = db_input($_REQUEST['name'] ?? '');
        $vMobileNo = db_input($_REQUEST['mob'] ?? '');
        $iPax = intval($_REQUEST['pax'] ?? 0);
        $iBaggage = intval($_REQUEST['baggage'] ?? 0);


        $pickUpLocData = $_REQUEST['pickUpLoc'] ?? [];
        $dropLocData = $_REQUEST['dropLoc'] ?? [];

        // Extract location name and coordinates
        $vPickUpLocation = db_input($pickUpLocData['loc'] ?? '');
        $vDropLocation = db_input($dropLocData['loc'] ?? '');

        // Extract and format lat/lng coordinates
        $vLatLong_From = '';
        if (!empty($pickUpLocData['lat']) && !empty($pickUpLocData['lng'])) {
            $vLatLong_From = $pickUpLocData['lat'] . ',' . $pickUpLocData['lng'];
        }

        $vLatLong_To = '';
        if (!empty($dropLocData['lat']) && !empty($dropLocData['lng'])) {
            $vLatLong_To = $dropLocData['lat'] . ',' . $dropLocData['lng'];
        }

        $distance = getRoadDistance($pickUpLocData['lat'], $pickUpLocData['lng'], $dropLocData['lat'], $dropLocData['lng']);


        $vLandmark = db_input($_REQUEST['landMark'] ?? '');
        $vPickUpTime = db_input($_REQUEST['pickUpDateTime'] ?? null);

        $iVehicleCatID = intval($_REQUEST['vehiCat'] ?? 0);
        $vInstructions = db_input($_REQUEST['intruc']) ?? '';
        $vRemarks = db_input($_REQUEST['remarks']) ?? '';
        $vTravelNotes = db_input($_REQUEST['travelNotes'] ?? '');
        $disposalFlag = strtoupper(trim((string)(isset($_REQUEST['disposal']) ? $_REQUEST['disposal'] : 'N')));
        $cReturnTrip = ($disposalFlag === 'Y' || $disposalFlag === '1' || $disposalFlag === 'YES' || $disposalFlag === 'TRUE')
            ? 'N'
            : ((strtoupper(trim((string)($_REQUEST['returnTrip'] ?? 'N'))) === 'Y') ? 'Y' : 'N');

        // $tripType = intval($_REQUEST['tripType'] ?? 0);
        // $cDisposal = ($tripType == 3) ? 'Y' : 'N';
        // $cDisposal = ($_REQUEST['disposal'] === true || $_REQUEST['disposal'] === 'true') ? 'Y' : 'N';
        $cDisposal = isset($_REQUEST['disposal']) ? $_REQUEST['disposal'] : 'N';
        $vReturnTime = !empty($_REQUEST['returnTime']) ? db_input($_REQUEST['returnTime']) : null;

        $iGuestID = intval($_REQUEST['guestID'] ?? 0);
        $iFStaffID = intval($_REQUEST['staffID'] ?? 0);
        $iVendorID = intval($_REQUEST['vendorID'] ?? 0);
        $iFleet_StationID = intval($_REQUEST['stationID'] ?? 0);

        if (empty($vPickUpTime)) {
            echo json_encode([
                "error" => ["message" => "Required fields missing"],
                "statusCode" => 401
            ]);
            exit;
        }

        // Confirm booking exists and is active
        $checkSql = "SELECT * FROM fleet_booking WHERE iFleet_BookingID = $iFleet_BookingID AND cStatus != 'X' LIMIT 1";
        $checkRes = sql_query($checkSql);
        if (sql_num_rows($checkRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found"],
                "statusCode" => 404
            ]);
            exit;
        }
        $existingBooking = sql_fetch_assoc($checkRes);
        $iAppReqID = intval($existingBooking['iAppReqID'] ?? 0);
        if ($iAppReqID > 0) {
            $vName = db_input($existingBooking['vName'] ?? '');
            $vMobileNo = db_input($existingBooking['vMobileNo'] ?? '');
            $iGuestID = intval($existingBooking['iGuestID'] ?? 0);
        } elseif (empty($vName) || empty($vMobileNo)) {
            echo json_encode([
                "error" => ["message" => "Required fields missing"],
                "statusCode" => 401
            ]);
            exit;
        }
        $trip = fleetTripValues($_REQUEST, $cDisposal, $existingBooking);
        if (empty($trip['ok'])) {
            echo json_encode([
                "error" => ["message" => $trip['message']],
                "statusCode" => intval($trip['statusCode'] ?? 400)
            ]);
            exit;
        }
        $iVenChartType = intval($trip['chartType']);
        $iRateChartLocID = intval($trip['locId']);
        $fromSql = fleetSqlDateTime($trip['fromTime']);
        $toSql = fleetSqlDateTime($trip['toTime']);
        $iStartKm = intval($trip['startKm']);
        $iEndKm = intval($trip['endKm']);
        $prevVendorID = intval($existingBooking['iVendorID'] ?? 0);
        // Vendor assigned by = same person who added the request
        $addedByUserID = intval($existingBooking['iAdded_UserID'] ?? $user_id);
        //         $fromLoc = isset($_REQUEST['fromLoc']) ? intval($_REQUEST['fromLoc']) : '';
        //         $toLoc = isset($_REQUEST['toLoc']) ? intval($_REQUEST['toLoc']) : '';
        //         $ratekms = 0;

        //         $rateSql = "
        //     SELECT iKms 
        //     FROM fleet_ratechart 
        //     WHERE iFleet_LocationID_From = $fromLoc
        //       AND iFleet_LocationID_To = $toLoc AND cStatus='A' 
        //     LIMIT 1
        // ";

        //         $rateRes = sql_query($rateSql);

        //         if ($rateRes && sql_num_rows($rateRes) > 0) {
        //             $rateRow = sql_fetch_assoc($rateRes);
        //             $ratekms = intval($rateRow['iKms']);
        //         }


        $vReturnTimeVal = (!empty($vReturnTime)) ? "'" . $vReturnTime . "'" : "NULL";
        $dtNow = date('Y-m-d H:i:s');

        // $kms = isset($_REQUEST['kms']) ? $_REQUEST['kms'] : 0;

        $vendorAssignSql = '';
        if ($iVendorID > 0) {
            $vendorAssignSql = ",
                vVendorAssignedBy = " . intval($addedByUserID);
            if ($iVendorID !== $prevVendorID || empty($existingBooking['dtVendorAssigned'])) {
                $vendorAssignSql .= ",
                dtVendorAssigned = '" . db_input($dtNow) . "'";
            }
        } else {
            $vendorAssignSql = ",
                vVendorAssignedBy = 0,
                dtVendorAssigned = NULL";
        }

        $updateSql = "
            UPDATE fleet_booking SET
                iBookedBy = " . intval($iBookedBy) . ",
                 vBookedBy = '" . $bookedByName . "',
                cBookingFor = '" . db_input($cBookingFor) . "',
                iFleet_TrvPurID = " . intval($iFleet_TrvPurID) . ",
                iFleet_TrvTypeID = " . intval($iFleet_TrvTypeID) . ",
                iPropertyID = " . intval($iPropertyID) . ",
                iFleet_BKCatID = " . intval($iFleet_BKCatID) . ",
                vInstructions = '" . $vInstructions . "',
                vRemarks = '" . $vRemarks . "',
                vTravelNotes = '" . $vTravelNotes . "',
                cReturnTrip = '" . db_input($cReturnTrip) . "',
                " . ($iAppReqID > 0 ? "" : "vName = '" . $vName . "', vMobileNo = '" . db_input($vMobileNo) . "',") . "
                iGuestID = " . intval($iGuestID) . ",
                iFStaffID = " . intval($iFStaffID) . ",
                iPax = " . intval($iPax) . ",
                iBaggage = " . intval($iBaggage) . ",
                vPickUpLocation = '" . db_input($vPickUpLocation) . "',
                vPickUpTime = '" . db_input($vPickUpTime) . "',
                vDropLocation = '" . db_input($vDropLocation) . "',
                vLatLong_From = '" . db_input($vLatLong_From) . "',
                vLatLong_To = '" . db_input($vLatLong_To) . "',
                vLandmark ='" . db_input($vLandmark) . "',
                iVehicleCatID = " . intval($iVehicleCatID) . ",
                cDisposal = '" . db_input($cDisposal) . "',
                tReturnTime = " . $vReturnTimeVal . ",   
                iOriginal_Kms = " . intval($distance) . ",
                iVendorID = " . intval($iVendorID) . ",
                iFleet_StationID = " . intval($iFleet_StationID) . ",
                iVenChartType = $iVenChartType,
                iRateChartLocID = $iRateChartLocID,
                dtFromTime = $fromSql,
                dtToTime = $toSql,
                iStartKm = $iStartKm,
                iEndKm = $iEndKm,
                dtUpdated = '" . db_input($dtNow) . "',
                iUpdated_UserID = " . intval($user_id) . "
                $vendorAssignSql
            WHERE iFleet_BookingID = " . intval($iFleet_BookingID) . "
        ";

        $okUpdate = sql_query($updateSql);
        if (!$okUpdate) {
            echo json_encode([
                "error" => ["message" => "Failed to update booking"],
                "statusCode" => 500
            ]);
            exit;
        }
        $logName = $iAppReqID > 0 ? ($existingBooking['vName'] ?? '') : ($_REQUEST['name'] ?? '');
        LogBookingUpdated($iFleet_BookingID, $logName, 'Booking details updated', $user_id);
        $pickUpLocRaw = $_REQUEST['pickUpLoc'] ?? [];
        $dropLocRaw = $_REQUEST['dropLoc'] ?? [];
        queueFleetBookingDatChanges($iFleet_BookingID, $user_id, $existingBooking, [
            'vBookedBy' => $_REQUEST['bookedByName'] ?? '',
            'cBookingFor' => $_REQUEST['bookedFor'] ?? '',
            'iFleet_TrvPurID' => $_REQUEST['travelPurpose'] ?? 0,
            'iFleet_TrvTypeID' => $_REQUEST['travelType'] ?? 0,
            'iPropertyID' => $_REQUEST['property'] ?? 0,
            'iFleet_BKCatID' => $_REQUEST['bookingCat'] ?? 0,
            'vInstructions' => $_REQUEST['intruc'] ?? '',
            'vRemarks' => $_REQUEST['remarks'] ?? '',
            'vTravelNotes' => $_REQUEST['travelNotes'] ?? '',
            'cReturnTrip' => $cReturnTrip,
            'vName' => $iAppReqID > 0 ? ($existingBooking['vName'] ?? '') : ($_REQUEST['name'] ?? ''),
            'vMobileNo' => $iAppReqID > 0 ? ($existingBooking['vMobileNo'] ?? '') : ($_REQUEST['mob'] ?? ''),
            'iFStaffID' => $_REQUEST['staffID'] ?? 0,
            'iPax' => $_REQUEST['pax'] ?? 0,
            'iBaggage' => $_REQUEST['baggage'] ?? 0,
            'vPickUpLocation' => is_array($pickUpLocRaw) ? ($pickUpLocRaw['loc'] ?? '') : '',
            'vPickUpTime' => $_REQUEST['pickUpDateTime'] ?? '',
            'vDropLocation' => is_array($dropLocRaw) ? ($dropLocRaw['loc'] ?? '') : '',
            'vLandmark' => $_REQUEST['landMark'] ?? '',
            'iVehicleCatID' => $_REQUEST['vehiCat'] ?? 0,
            'cDisposal' => isset($_REQUEST['disposal']) ? $_REQUEST['disposal'] : 'N',
            'tReturnTime' => $_REQUEST['returnTime'] ?? '',
            'iVendorID' => $_REQUEST['vendorID'] ?? 0,
            'iFleet_StationID' => $_REQUEST['stationID'] ?? 0,
            'iVenChartType' => $iVenChartType,
            'iRateChartLocID' => $iRateChartLocID,
            'dtFromTime' => $trip['fromTime'] ?? '',
            'dtToTime' => $trip['toTime'] ?? '',
            'iStartKm' => $iStartKm,
            'iEndKm' => $iEndKm,
        ], fleetBookingDatTrackedFields());

        $responseData = [
            "message" => "Booking updated successfully",
            "bookingId" => $iFleet_BookingID,
            "chartType" => $iVenChartType,
            "rateChartLocID" => $iRateChartLocID
        ];
        if ($iAppReqID > 0) {
            require_once __DIR__ . '/ft_app_booking.php';
            $appSync = pushFleetBookingToApp($iFleet_BookingID);
            $responseData['appReqID'] = $iAppReqID;
            $responseData['appSync'] = !empty($appSync['ok']) ? 'updated' : ($appSync['message'] ?? 'App update failed');
        }
        echo json_encode([
            "data" => $responseData,
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: VIEW =====================
    case 'VIEW':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);

        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "bookingId missing or invalid"],
                "statusCode" => 400
            ]);
            exit;
        }
        $tripStatusArr = [];
        foreach ($FLEET_TRIP_STATUS as $id => $name) {
            $tripStatusArr[] = ['id' => $id, 'name' => $name];
        }


        // $fleetRate = sql_query("
        //     SELECT fr.iFleet_RateID,
        //         fr.iFleet_StationID, CONCAT(lf.vName, ' to ', lt.vName) AS vRouteName
        //     FROM fleet_ratechart fr
        //     LEFT JOIN fleet_location lf
        //         ON lf.iFleet_LocationID = fr.iFleet_LocationID_From
        //     LEFT JOIN fleet_location lt
        //         ON lt.iFleet_LocationID = fr.iFleet_LocationID_To
        //     WHERE fr.cStatus = 'A'
        //     AND '$NOW' BETWEEN fr.dtApplicable_From AND fr.dtApplicable_To
        //     ORDER BY fr.iFleet_StationID, fr.iRank
        // ");
        $fleetRateArr = [];

        // while ($row = sql_fetch_assoc($fleetRate)) {
        //     $fleetRateArr[$row['iFleet_StationID']][] = [
        //         'fleet_RateID' => $row['iFleet_RateID'],
        //         'routeName'     => $row['vRouteName']
        //     ];
        // }
        $stationArr = [['id' => 0, 'name' => 'Choose', 'routes' => []]];

        $FLEET_STATION = GetXArrFromYID(
            "SELECT iFlt_StationID, vName FROM fleet_station WHERE cStatus='A' ORDER BY iRank",
            "3"
        );

        foreach ($FLEET_STATION as $id => $name) {
            $stationArr[] = [
                'id' => $id,
                'name' => $name,
                'routes' => isset($fleetRateArr[$id]) ? $fleetRateArr[$id] : []
            ];
        }


        $viewSql = "
            SELECT 
                fb.iFleet_BookingID,
                fb.vName,
                fb.vMobileNo,
                fb.cBookingFor,
                fb.vPickUpLocation,
                fb.vDropLocation,
                fb.vPickUpTime,
                fb.vInstructions,
                fb.vRemarks,
                fb.vTravelNotes,
                fb.cReturnTrip,
                fb.iVehicleCatID,
                fb.iPax,
                fb.iBaggage,
                fb.iVehicleID,
                fb.iDriverID,
                fb.iAdded_UserID,
                fb.cStatus as bookingStatus,
                fb.cType as currentStatus,
                fb.vBookingCode,
                fb.iBookedBy as bookedById,
                fb.vBookedBy as bookedBy,
                fb.iFleet_RateID,
                fb.iVenChartType,
                fb.iRateChartLocID,
                fb.dtFromTime,
                fb.dtToTime,
                fb.iStartKm,
                fb.iEndKm,
                fb.iFleet_StationID,
                fb.cDisposal,
                fb.iVendorID,
                fb.dtAdded,
                fbc.vName as bookingCategoryName,
                p.vName as propertyName,
                d.vName as departmentName,
                s.vName as bookedByName,
                vc.vName as vehicleCategoryName,
                ftp.vName as travelPurposeName,
                ftt.vName as travelTypeName,
                v.vRnum as assignedVehicleRegNo,
                vcat.vName as assignedVehicleCategoryName,
                dr.vName as assignedDriverName,
                dr.vMobileNum as assignedDriverMobile,
                fst.vName as stationName,
                vend.vName as vendorName,
                vend.vContactNum as vendorMobile
            FROM fleet_booking fb
            LEFT JOIN fleet_bookingcategory fbc ON fb.iFleet_BKCatID = fbc.iFleet_BkCatID
            LEFT JOIN property p ON fb.iPropertyID = p.iPropertyID
            LEFT JOIN fleet_staff fs ON fb.iFStaffID = fs.iFStaffID
            LEFT JOIN department d ON fs.iDepartmentID = d.iDepartmentID
            LEFT JOIN fleet_staff s ON fb.iBookedBy = s.iFStaffID
            LEFT JOIN vehicle_category vc ON fb.iVehicleCatID = vc.iVCatID
            LEFT JOIN fleet_travelpurpose ftp ON fb.iFleet_TrvPurID = ftp.iFleet_TrvPurID
            LEFT JOIN fleet_traveltype ftt ON fb.iFleet_TrvTypeID = ftt.iFleet_TrvTypeID
            LEFT JOIN vehicle v ON fb.iVehicleID = v.iVehicleID AND v.cStatus = 'A'
            LEFT JOIN vehicle_category vcat ON v.iCatID = vcat.iVCatID AND vcat.cStatus = 'A'
            LEFT JOIN driver dr ON fb.iDriverID = dr.iDriverID AND dr.cStatus = 'A'
            LEFT JOIN fleet_station fst ON fb.iFleet_StationID = fst.iFlt_StationID
            LEFT JOIN vendor vend ON fb.iVendorID = vend.iVendorID
            WHERE fb.iFleet_BookingID = $iFleet_BookingID AND fb.cStatus != 'X'
            LIMIT 1
        ";

        $viewRes = sql_query($viewSql);

        if (sql_num_rows($viewRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found"],
                "statusCode" => 404
            ]);
            exit;
        }

        $booking = sql_fetch_assoc($viewRes);

        // Vendor user access check: booking must match their vendor and assigned stations
        $vendorID = getVendorIDForUser($user_id);
        if ($vendorID > 0) {
            $bookingVendorID = intval($booking['iVendorID'] ?? 0);
            $bookingStationID = intval($booking['iFleet_StationID'] ?? 0);
            $userStations = getVendorUserStations($user_id);

            if ($bookingVendorID !== $vendorID || !in_array($bookingStationID, $userStations)) {
                echo json_encode([
                    "error" => ["message" => "Access denied"],
                    // "bookingVendorID" => $bookingVendorID,
                    // "userVendorID" => $vendorID,
                    // "bookingStationID" => $bookingStationID,
                    // "userStations" => $userStations,
                    "statusCode" => 403
                ]);
                exit;
            }
        }

        // Use passenger details directly from fleet_booking table
        $passengerName = $booking['vName'];
        $passengerMobile = $booking['vMobileNo'];
        // $guestStaffType = ($booking['cBookingFor'] === 'S') ? 'Staff' : 'Guest';
        $guestStaffType = $booking['cBookingFor'];


        $pickupDateTime = '';
        if (!empty($booking['vPickUpTime'])) {
            $pickupDateTime = date('d-m-Y H:i', strtotime($booking['vPickUpTime']));
        }

        $dtCreated = '';
        if (!empty($booking['dtAdded'])) {
            $dtCreated = date('d-m-Y H:i', strtotime($booking['dtAdded']));
        }

        $vehicleHistorySql = "
           SELECT vc.vName as vehicleCategory, v.vRnum as regNo, fb.vPickUpTime as travelDateTime 
           FROM fleet_booking fb 
           LEFT JOIN vehicle v ON fb.iVehicleID = v.iVehicleID 
           LEFT JOIN vehicle_category vc ON v.iCatID = vc.iVCatID 
           WHERE fb.iVehicleID IS NOT NULL 
           AND fb.iVehicleID > 0 
           AND fb.iFleet_BookingID != $iFleet_BookingID 
           AND fb.cStatus = 'A' 
           AND (
               (fb.vName = '" . db_input($booking['vName']) . "' AND fb.vMobileNo = '" . db_input($booking['vMobileNo']) . "')
               OR (fb.iGuestID > 0 AND fb.iGuestID = " . intval($booking['iGuestID'] ?? 0) . ")
               OR (fb.iFStaffID > 0 AND fb.iFStaffID = " . intval($booking['iFStaffID'] ?? 0) . ")
           )
           ORDER BY fb.vPickUpTime DESC;
        ";
        $vehicleHistoryRes = sql_query($vehicleHistorySql);
        $vehicleHistory = [];

        while ($historyRow = sql_fetch_assoc($vehicleHistoryRes)) {
            $travelDateTime = '';
            if (!empty($historyRow['travelDateTime'])) {
                $travelDateTime = date('d-m-Y', strtotime($historyRow['travelDateTime']));
            }

            $vehicleHistory[] = [
                'vehicleCategory' => $historyRow['vehicleCategory'] ?? 'N/A',
                'regNo' => $historyRow['regNo'] ?? 'N/A',
                'date' => $travelDateTime
            ];
        }

        // Check if vehicle and driver are assigned
        $isVehicleAssigned = !empty($booking['iVehicleID']) && intval($booking['iVehicleID']) > 0;
        $isDriverAssigned = !empty($booking['iDriverID']) && intval($booking['iDriverID']) > 0;

        $bookedByName = '';
        if (intval($booking['bookedById']) > 0) {
            $bookedByName = db_output2($booking['bookedByName'] ?? '');
        }
        $instructionsBy = db_output2($booking['bookedBy'] ?? '');

        $cancelModule = checkUserModuleAccess($user_id, 'FLEET_REQUEST_CANCEL');

        $isOwner = intval($booking['iAdded_UserID']) == $user_id;
        $notCancelled = $booking['bookingStatus'] != 'C';

        // Allow cancel only if module access or owner
        $canCancel = ($cancelModule || $isOwner || $notCancelled);

        $requestDetails = [
            'bookingId' => intval($booking['iFleet_BookingID']),
            'bookingCode' => (!empty($booking['vBookingCode'])) ? db_output2($booking['vBookingCode']) : 'N/A',
            'passengerName' => db_output2($passengerName),
            'mobile' => $passengerMobile,
            'guestStaffType' => $guestStaffType,
            'bookingCategory' => db_output2($booking['bookingCategoryName']) ?? 'N/A',
            'propertyValue' => db_output2($booking['propertyName']) ?? 'N/A',
            'pickupFrom' => db_output2($booking['vPickUpLocation']) ?? '',
            'dropTo' => db_output2($booking['vDropLocation']) ?? '',
            'dateTime' => $pickupDateTime,
            'dtcreated' => $dtCreated,
            'instructions' => db_output2($booking['vInstructions']) ?? '',
            'remarks' => db_output2($booking['vRemarks']) ?? '',
            'travelNotes' => db_output2($booking['vTravelNotes'] ?? ''),
            'disposal' => in_array(strtoupper(trim((string)($booking['cDisposal'] ?? 'N'))), ['Y', '1', 'YES', 'TRUE'], true) ? 'Y' : 'N',
            'returnTrip' => (strtoupper(trim((string)($booking['cReturnTrip'] ?? 'N'))) === 'Y') ? 'Y' : 'N',
            'vehiCat' => intval($booking['iVehicleCatID'] ?? 0),
            'passengers' => intval($booking['iPax'] ?? 0),
            'baggage' => intval($booking['iBaggage'] ?? 0),
            'bookedBy' => $bookedByName,
            'instructionsBy' => $instructionsBy,
            'vehicleCategory' => db_output2($booking['vehicleCategoryName']) ?? 'N/A',
            'travelPurpose' => $booking['travelPurposeName'] ?? 'N/A',
            'travelType' => $booking['travelTypeName'] ?? 'N/A',
            'departmentName' => $booking['departmentName'] ?? '',
            'isVehicleAssigned' => $isVehicleAssigned,
            'isDriverAssigned' => $isDriverAssigned,
            'assignedVehicle' => $isVehicleAssigned ? [
                'id' => intval($booking['iVehicleID']),
                'regNo' => db_output2($booking['assignedVehicleRegNo'] ?? ''),
                'categoryName' => db_output2($booking['assignedVehicleCategoryName'] ?? '')
            ] : null,
            'assignedDriver' => $isDriverAssigned ? [
                'id' => intval($booking['iDriverID']),
                'name' => db_output2($booking['assignedDriverName'] ?? ''),
                'mobile' => db_output2($booking['assignedDriverMobile'] ?? '')
            ] : null,
            'tripStatus' => isset($booking['currentStatus']) ? $booking['currentStatus'] : 'N',
            'bookingStatus' => isset($booking['bookingStatus']) ? $booking['bookingStatus'] : 'C',
            'canCancel' => $canCancel,
            'rateID' => intval($booking['iFleet_RateID']),
            'chartType' => intval($booking['iVenChartType'] ?? 0),
            'rateChartLocID' => intval($booking['iRateChartLocID'] ?? 0),
            'fromTime' => fleetTripDateTime($booking['dtFromTime'] ?? ''),
            'toTime' => fleetTripDateTime($booking['dtToTime'] ?? ''),
            'startKm' => intval($booking['iStartKm'] ?? 0),
            'endKm' => intval($booking['iEndKm'] ?? 0),
            'stationID' => intval($booking['iFleet_StationID'] ?? 0),
            'stationName' => db_output2($booking['stationName'] ?? ''),
            'vendorID' => intval($booking['iVendorID'] ?? 0),
            'vendorName' => db_output2($booking['vendorName'] ?? ''),
            'vendorMobile' => db_output2($booking['vendorMobile'] ?? '')
            // 'tripStatus' => isset($FLEET_TRIP_STATUS[$booking['currentStatus']]) ? $FLEET_TRIP_STATUS[$booking['currentStatus']] : 'Not Started'
            // "status" => $booking['currentStatus']
        ];

        $viewData = [
            "requestDetails" => $requestDetails,
            "vehicleHistory" => $vehicleHistory,
            "tripStatusOpts" => $tripStatusArr,
            "stationArr" => $stationArr
        ];

        $isDisposal = strtoupper(trim((string)($booking['cDisposal'] ?? 'N'))) === 'Y';
        if (!$isDisposal) {
            $viewData['rateChartLocations'] = fleetRateChartLocations();
        }

        echo json_encode([
            "data" => $viewData,
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: SEARCH_VEHICLE =====================
    case 'SEARCH_VEHICLE':
        $keyword = db_input($_REQUEST['keyword'] ?? '');
        $categoryID = intval($_REQUEST['categoryID'] ?? 0);
        $typeID = intval($_REQUEST['typeID'] ?? 0);
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $stationID = intval($_REQUEST['stationID'] ?? 0);
        $status = (isset($_REQUEST['status']) && $_REQUEST['status'] != 0) ? $_REQUEST['status'] : '';
        // error_log("status:  $status");

        // Get vehicle categories for dropdown options
        $vehicleCategorySql = "SELECT iVCatID, vName, iCapacity FROM vehicle_category WHERE cType IN ('B','F') AND cStatus = 'A' ORDER BY vName";
        $vehicleCategoryRes = sql_query($vehicleCategorySql);

        $vehicleTypeOpt = [['id' => 0, 'name' => 'All']];
        foreach ($VEHICLE_DRIVER_TYPE as $id => $name) {
            $vehicleTypeOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $tripStatusOpts = [['id' => 0, 'name' => 'All']];
        foreach ($FLEET_TRIP_STATUS as $id => $name) {
            $tripStatusOpts[] = ['id' => $id, 'name' => $name];
        }

        $requestTypeArr = [['id' => 0, 'name' => 'All']];
        foreach ($REQUEST_TYPE_ARR as $id => $name) {
            $requestTypeArr[] = ['id' => $id, 'name' => $name];
        }

        $vehicleCategories = [];
        while ($categoryRow = sql_fetch_assoc($vehicleCategoryRes)) {
            $vehicleCategories[] = [
                'id' => intval($categoryRow['iVCatID']),
                'name' => db_output2($categoryRow['vName']),
                'capacity' => intval($categoryRow['iCapacity'])
            ];
        }

        // Get vehicles using the generic function with current status

        $vehicleData = GetVehicle_BasedOnSearch2($typeID, $categoryID, 'Y', '', '', $status);

        // If the logged-in user is a vendor, restrict to that vendor's vehicles/drivers only
        $vendorID = getVendorIDForUser($user_id);
        $bookingStationID = getBookingStationID($iFleet_BookingID);

        // For vendor users: derive effective station(s) from users_station_assoc
        // and deny access if the booking station is not among their assigned stations
        $vendorUserStations = [];
        if ($vendorID > 0) {
            $vendorUserStations = getVendorUserStations($user_id);
            if ($iFleet_BookingID > 0 && !empty($vendorUserStations) && !in_array($bookingStationID, $vendorUserStations)) {
                echo json_encode([
                    "error" => ["message" => "Access denied"],
                    "statusCode" => 403
                ]);
                exit;
            }
        }

        // Station dropdown (vendor users only see their assigned stations)
        $stationOpt = [['id' => 0, 'name' => 'All']];
        $stationOptSql = "SELECT iFlt_StationID, vName FROM fleet_station WHERE cStatus='A'";
        if ($vendorID > 0 && !empty($vendorUserStations)) {
            $stationOptSql .= " AND iFlt_StationID IN (" . implode(',', array_map('intval', $vendorUserStations)) . ")";
        }
        $stationOptSql .= " ORDER BY iRank";
        $stationOptRes = sql_query($stationOptSql);
        while ($stationRow = sql_fetch_assoc($stationOptRes)) {
            $stationOpt[] = [
                'id' => intval($stationRow['iFlt_StationID']),
                'name' => db_output2($stationRow['vName'])
            ];
        }

        // Build vehicle station filter:
        // - Explicit stationID from request takes priority
        // - Vendor users: their assigned stations
        // - Otherwise: booking station (when stationID not explicitly sent as All)
        if ($stationID > 0) {
            if ($vendorID > 0 && !empty($vendorUserStations) && !in_array($stationID, $vendorUserStations)) {
                echo json_encode([
                    "error" => ["message" => "Access denied"],
                    "statusCode" => 403
                ]);
                exit;
            }
            $stationFilter = [$stationID];
        } elseif (isset($_REQUEST['stationID']) && $stationID === 0) {
            // Explicit All
            $stationFilter = ($vendorID > 0 && !empty($vendorUserStations)) ? $vendorUserStations : [];
        } elseif ($vendorID > 0 && !empty($vendorUserStations)) {
            $stationFilter = $vendorUserStations;
        } elseif ($bookingStationID > 0) {
            $stationFilter = [$bookingStationID];
        } else {
            $stationFilter = [];
        }

        $vehicleStationMap = [];
        if (!empty($stationFilter)) {
            $stationIn = implode(',', $stationFilter);
            $vehicleIDs = array_keys($vehicleData);
            if (!empty($vehicleIDs)) {
                $res = sql_query(
                    "SELECT iVehicleID FROM vehicle_station_assoc
                     WHERE iFlt_StationID IN ($stationIn)
                     AND iVehicleID IN (" . implode(',', array_map('intval', $vehicleIDs)) . ")"
                );
                while ($r = sql_fetch_assoc($res)) {
                    $vehicleStationMap[intval($r['iVehicleID'])] = true;
                }
            }
        }

        $vehicles = [];
        $currentlyAssigned = [];
        $availableVehicles = [];

        foreach ($vehicleData as $vehicleID => $vehData) {
            // Restrict to the logged-in vendor's own vehicles/drivers
            if ($vendorID > 0 && intval($vehData['VENDOR_ID'] ?? 0) !== $vendorID) {
                continue;
            }

            // Restrict to vehicles mapped to the effective station(s)
            if (!empty($stationFilter)) {
                if (!isset($vehicleStationMap[intval($vehicleID)])) {
                    continue;
                }
                // Note: driver station check intentionally removed — a vehicle assigned to
                // the station is sufficient; the driver follows the vehicle assignment.
            }

            // Apply keyword filter if provided (matches vehicle reg no, name, or driver name)
            if (!empty($keyword)) {
                $keywordMatch = false;
                if (
                    stripos((string)($vehData['NUM'] ?? ''), $keyword) !== false ||
                    stripos((string)($vehData['NAME'] ?? ''), $keyword) !== false ||
                    (!empty($vehData['DRIVER_NAME']) && stripos((string)$vehData['DRIVER_NAME'], $keyword) !== false)
                ) {
                    $keywordMatch = true;
                }
                if (!$keywordMatch)
                    continue;
            }

            // Get vehicle category details
            $categoryName = '';
            $capacity = 0;
            foreach ($vehicleCategories as $cat) {
                if ($cat['id'] == $vehData['CAT_ID']) {
                    $categoryName = $cat['name'];
                    $capacity = $cat['capacity'];
                    break;
                }
            }

            // Check if this vehicle is currently assigned to the booking
            $assignedVeh = false;
            $tripAssignmentSql = "SELECT iVehicleID FROM fleet_booking 
                                 WHERE iFleet_BookingID = $iFleet_BookingID 
                                 AND iVehicleID = $vehicleID 
                                 AND cStatus = 'A'";
            $tripAssignmentRes = sql_query($tripAssignmentSql);
            if (sql_num_rows($tripAssignmentRes) > 0) {
                $assignedVeh = true;
            }

            // Get next trip time from BOOKINGS array
            $lastAssignedTime = null;
            $lastAssigned = false;
            $nextTripTime = null;
            $bookingStatus = 'I';

            // BOOKINGS array contains future trips, get the earliest one as next trip
            if (!empty($vehData['BOOKINGS'])) {
                // Sort by pickup time ascending to get the next trip
                $bookings = $vehData['BOOKINGS'];
                usort($bookings, function ($a, $b) {
                    return strtotime($a['PICKUP_TIME']) - strtotime($b['PICKUP_TIME']);
                });
                $nextTripTime = $bookings[0]['PICKUP_TIME'];
             //   $bookingStatus = $bookings[0]['TYPE_ID'];
            }

            $vehicleDataFormatted = [
                'id' => intval($vehicleID),
                'regNo' => db_output2($vehData['NUM']),
                'vehicletype' => intval($vehData['TYPE_ID']),
                'categoryId' => intval($vehData['CAT_ID']),
                'categoryName' => db_output2($categoryName),
                'capacity' => intval($capacity),
                'lastAssigned' => $lastAssigned,
                'lastAssignedTime' => $lastAssignedTime,
                'alreadyAssigned' => $assignedVeh,
                'driverID' => intval($vehData['DRIVER_ID'] ?? 0),
                'driverName' => db_output2($vehData['DRIVER_NAME'] ?? ''),
                'driverMobile' => db_output2($vehData['DRIVER_NUM'] ?? ''),
                'nextTripTime' => $nextTripTime ? date('d/m/Y H:i', strtotime($nextTripTime)) : null,
                'disposal' => false,
                'status' => 'A',
                'bookings' => $vehData['BOOKINGS'] // Include booking details for reference
            ];

            // Separate currently assigned vehicles to show them first
            if ($assignedVeh) {
                $currentlyAssigned[] = $vehicleDataFormatted;
            } else {
                $availableVehicles[] = $vehicleDataFormatted;
            }
        }

        // Merge arrays with currently assigned vehicles first
        $vehicles = array_merge($currentlyAssigned, $availableVehicles);

        /* ===== COMMENTED OUT: Previous search implementation =====
        $whereConditions = ["v.cStatus = 'A' AND vc.cType IN('B','F')"];

        // Add keyword search (search in vehicle registration number and category name)
        if (!empty($keyword)) {
            $whereConditions[] = "(UPPER(v.vRnum) LIKE UPPER('%" . db_input($keyword) . "%') OR UPPER(vc.vName) LIKE UPPER('%" . db_input($keyword) . "%'))";
        }

        if ($categoryID > 0) {
            $whereConditions[] = "v.iCatID = $categoryID";
        }

        if ($typeID > 0) {
            $whereConditions[] = "v.iType = $typeID";
        }

        $whereClause = implode(' AND ', $whereConditions);

        // First get all vehicles without driver info to avoid duplicates
        $vehicleSql = "SELECT v.iVehicleID, v.vRnum, v.iCatID, v.iType as vehicletype,vc.cType as vehicleCatType, 
                              vc.vName as categoryName, vc.iCapacity
                       FROM vehicle v
                       LEFT JOIN vehicle_category vc ON v.iCatID = vc.iVCatID AND vc.cStatus = 'A'
                       WHERE $whereClause 
                       ORDER BY v.vRnum";
        $vehicleRes = sql_query($vehicleSql);

        $vehicles = [];
        $currentlyAssigned = [];
        $availableVehicles = [];

        while ($vehicleRow = sql_fetch_assoc($vehicleRes)) {
            $vehicleID = intval($vehicleRow['iVehicleID']);

            // Get the latest driver assignment for this vehicle
            $latestDriverSql = "SELECT dva.iDriverID, dva.dtAssigned_From, dva.dtAssigned_To,
                                       d.vName as driverName, d.vMobileNum as driverMobile
                                FROM driver_vehicle_assoc dva
                                LEFT JOIN driver d ON dva.iDriverID = d.iDriverID AND d.cStatus = 'A'
                                WHERE dva.iVehicleID = $vehicleID 
                                AND dva.cStatus = 'A' 
                                AND dva.dtAssigned_To IS NULL
                                ORDER BY dva.dtAssigned_From DESC 
                                LIMIT 1";
            $latestDriverRes = sql_query($latestDriverSql);

            $isAssigned = false;
            $driverID = 0;
            $driverName = '';
            $driverMobile = '';

            if (sql_num_rows($latestDriverRes) > 0) {
                $driverRow = sql_fetch_assoc($latestDriverRes);
                $isAssigned = true;
                $driverID = intval($driverRow['iDriverID']);
                $driverName = $driverRow['driverName'] ?? '';
                $driverMobile = $driverRow['driverMobile'] ?? '';
            }

            // Check if this vehicle is currently assigned to the booking
            $assignedVeh = false;
            $tripAssignmentSql = "SELECT iVehicleID FROM fleet_booking 
                                 WHERE iFleet_BookingID = $iFleet_BookingID 
                                 AND iVehicleID = $vehicleID 
                                 AND cStatus = 'A'";
            $tripAssignmentRes = sql_query($tripAssignmentSql);
            if (sql_num_rows($tripAssignmentRes) > 0) {
                $assignedVeh = true;
            }

            // Skip vehicles that are previously allocated (but not currently assigned to this booking)
            if (!$assignedVeh) {
                $previouslyAllocatedSql = "SELECT iVehicleID FROM fleet_booking 
                                          WHERE iVehicleID = $vehicleID 
                                          AND cStatus = 'A' 
                                          AND cType NOT IN ('C', 'X')
                                          AND iFleet_BookingID != $iFleet_BookingID";
                $previouslyAllocatedRes = sql_query($previouslyAllocatedSql);
                if (sql_num_rows($previouslyAllocatedRes) > 0) {
                    continue; // Skip this vehicle as it's previously allocated
                }
            }

            // Get the last time this vehicle was assigned (most recent booking)
            $lastAssignedSql = "SELECT vPickUpTime FROM fleet_booking 
                               WHERE iVehicleID = $vehicleID 
                               AND cStatus = 'A' 
                               AND vPickUpTime <= '$NOW' 
                               ORDER BY vPickUpTime DESC 
                               LIMIT 1";
            $lastAssignedRes = sql_query($lastAssignedSql);
            $lastAssignedTime = null;
            $lastAssigned = false;
            if (sql_num_rows($lastAssignedRes) > 0) {
                $lastAssignedRow = sql_fetch_assoc($lastAssignedRes);
                $lastAssignedTime = $lastAssignedRow['vPickUpTime'];
                $lastAssigned = true;
            }

            $nextTripSql = "SELECT vPickUpTime
                           FROM fleet_booking 
                           WHERE iVehicleID = $vehicleID 
                           AND cStatus = 'A' 
                           AND vPickUpTime > '$NOW' 
                           ORDER BY vPickUpTime ASC 
                           LIMIT 1";
            $nextTripRes = sql_query($nextTripSql);

            $nextTripTime = null;
            if (sql_num_rows($nextTripRes) > 0) {
                $nextTripRow = sql_fetch_assoc($nextTripRes);
                $nextTripTime = $nextTripRow['vPickUpTime'];
            }

            $vehicleData = [
                'id' => $vehicleID,
                'regNo' => db_output2($vehicleRow['vRnum']),
                'vehicletype' => intval($vehicleRow['vehicletype']),
                'categoryId' => intval($vehicleRow['iCatID']),
                'categoryName' => db_output2($vehicleRow['categoryName'] ?? ''),
                'capacity' => intval($vehicleRow['iCapacity'] ?? 0),
                'lastAssigned' => $lastAssigned,
                'lastAssignedTime' => $lastAssignedTime,
                'alreadyAssigned' => $assignedVeh,
                'driverID' => $driverID,
                'driverName' => db_output2($driverName),
                'driverMobile' => db_output2($driverMobile),
                'nextTripTime' => $nextTripTime,
                "disposal" => false,
                "status" => 'A'
            ];

            // Separate currently assigned vehicles to show them first
            if ($assignedVeh) {
                $currentlyAssigned[] = $vehicleData;
            } else {
                $availableVehicles[] = $vehicleData;
            }
        }

        // Merge arrays with currently assigned vehicles first
        $vehicles = array_merge($currentlyAssigned, $availableVehicles);
        ===== END COMMENTED OUT SECTION ===== */

        echo json_encode([
            "data" => [
                "vehicleCategories" => $vehicleCategories,
                "vehicles" => $vehicles,
                "vehicleTypeOpt" => $vehicleTypeOpt,
                "tripStatusOpts" => $tripStatusOpts,
                "stationOpt" => $stationOpt
                //  "requestTypeArr" => $requestTypeArr
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: ASSIGN_REQUEST_VENDOR =====================
    
    case 'ASSIGN_REQUEST_VENDOR':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $iFleet_StationID = intval($_REQUEST['stationID'] ?? $_REQUEST['stationId'] ?? 0);
        $iVendorID = intval($_REQUEST['vendorID'] ?? $_REQUEST['vendorId'] ?? 0);

        if ($iFleet_BookingID <= 0 || $iFleet_StationID <= 0 || $iVendorID <= 0) {
            echo json_encode([
                "error" => [
                    "message" => "Booking ID, station and vendor are required"
                ],
                "statusCode" => 400
            ]);
            exit;
        }

        $bookingRes = sql_query("
            SELECT iFleet_BookingID, vName, iVendorID, iFleet_StationID, iVenChartType, iRateChartLocID, cDisposal
            FROM fleet_booking
            WHERE iFleet_BookingID = $iFleet_BookingID
              AND cStatus = 'A'
            LIMIT 1
        ");
        if (sql_num_rows($bookingRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found or cancelled"],
                "statusCode" => 404
            ]);
            exit;
        }
        $bookingData = sql_fetch_assoc($bookingRes);

        $stationExists = intval(GetXFromYID(
            "SELECT iFlt_StationID
             FROM fleet_station
             WHERE iFlt_StationID = $iFleet_StationID
               AND cStatus = 'A'"
        ));
        if ($stationExists <= 0) {
            echo json_encode([
                "error" => ["message" => "Station not found or inactive"],
                "statusCode" => 404
            ]);
            exit;
        }

        $vendorExists = intval(GetXFromYID(
            "SELECT iVendorID
             FROM vendor
             WHERE iVendorID = $iVendorID
               AND cStatus = 'A'"
        ));
        if ($vendorExists <= 0) {
            echo json_encode([
                "error" => ["message" => "Vendor not found or inactive"],
                "statusCode" => 404
            ]);
            exit;
        }

        $vendorAtStation = intval(GetXFromYID(
            "SELECT COUNT(*)
             FROM vendor_station_assoc
             WHERE iVendorID = $iVendorID
               AND iFlt_StationID = $iFleet_StationID"
        ));
        if ($vendorAtStation <= 0) {
            echo json_encode([
                "error" => ["message" => "Vendor does not belong to the selected station"],
                "statusCode" => 400
            ]);
            exit;
        }

        $userVendorID = getVendorIDForUser($user_id);
        if ($userVendorID > 0 && $userVendorID !== $iVendorID) {
            echo json_encode([
                "error" => ["message" => "Access denied"],
                "statusCode" => 403
            ]);
            exit;
        }

        if ($userVendorID > 0) {
            $userStations = getVendorUserStations($user_id);
            if (!in_array($iFleet_StationID, $userStations)) {
                echo json_encode([
                    "error" => ["message" => "Access denied"],
                    "statusCode" => 403
                ]);
                exit;
            }
        }

        $chartType = intval($_REQUEST['chartType'] ?? ($_REQUEST['iVenChartType'] ?? 0));
        $locId = intval($_REQUEST['rateChartLocID'] ?? ($_REQUEST['iRateChartLocID'] ?? 0));
        $chartSql = '';
        if ($chartType > 0 || $locId > 0) {
            if ($chartType <= 0 || $locId <= 0) {
                echo json_encode([
                    "error" => ["message" => "chartType and rateChartLocID must both be sent"],
                    "statusCode" => 400
                ]);
                exit;
            }
            $disposalFlag = strtoupper(trim((string)($bookingData['cDisposal'] ?? 'N')));
            if ($disposalFlag === 'Y' || $disposalFlag === '1' || $disposalFlag === 'YES' || $disposalFlag === 'TRUE') {
                echo json_encode([
                    "error" => ["message" => "Disposal bookings do not use a rate chart location"],
                    "statusCode" => 400
                ]);
                exit;
            }
            $locRes = sql_query("SELECT l.iRateChartLocID
                                 FROM ft_ratechart_location l
                                 INNER JOIN ft_ratechart_type t ON t.iVenChartType = l.iVenChartType AND t.cStatus = 'A'
                                 WHERE l.iRateChartLocID = $locId
                                 AND l.iVenChartType = $chartType
                                 AND l.cStatus = 'A'
                                 LIMIT 1");
            if (sql_num_rows($locRes) == 0) {
                echo json_encode([
                    "error" => ["message" => "Location is not on this chart type"],
                    "statusCode" => 400
                ]);
                exit;
            }
            $chartSql = ",
                iVenChartType = $chartType,
                iRateChartLocID = $locId";
        } else {
            $chartType = intval($bookingData['iVenChartType'] ?? 0);
            $locId = intval($bookingData['iRateChartLocID'] ?? 0);
        }

        $dtVendorAssigned = NOW;
        $updateResult = sql_query("
            UPDATE fleet_booking
            SET iFleet_StationID = $iFleet_StationID,
                iVendorID = $iVendorID,
                vVendorAssignedBy = $user_id,
                dtVendorAssigned = '$dtVendorAssigned'
                $chartSql
            WHERE iFleet_BookingID = $iFleet_BookingID
              AND cStatus = 'A'
        ");

        if (!$updateResult) {
            echo json_encode([
                "error" => ["message" => "Failed to assign station and vendor"],
                "statusCode" => 500
            ]);
            exit;
        }

        LogBookingUpdated(
            $iFleet_BookingID,
            $bookingData['vName'] ?? '',
            'Station and vendor assigned',
            $user_id
        );
        $assignNew = [
            'iVendorID' => $iVendorID,
            'iFleet_StationID' => $iFleet_StationID,
        ];
        $assignFields = [
            ['col' => 'iVendorID', 'label' => 'vendor', 'lookup' => 'vendor'],
            ['col' => 'iFleet_StationID', 'label' => 'station', 'lookup' => 'station'],
        ];
        if ($chartSql !== '') {
            $assignNew['iVenChartType'] = $chartType;
            $assignNew['iRateChartLocID'] = $locId;
            $assignFields[] = ['col' => 'iVenChartType', 'label' => 'chart type', 'lookup' => 'chart_type'];
            $assignFields[] = ['col' => 'iRateChartLocID', 'label' => 'chart location', 'lookup' => 'chart_location'];
        }
        queueFleetBookingDatChanges($iFleet_BookingID, $user_id, $bookingData, $assignNew, $assignFields);

        echo json_encode([
            "data" => [
                "message" => "Station and vendor assigned successfully",
                "bookingId" => $iFleet_BookingID,
                "stationID" => $iFleet_StationID,
                "vendorID" => $iVendorID,
                "chartType" => $chartType,
                "rateChartLocID" => $locId
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: ASSIGN_REQUEST_VEHICLE =====================
    case 'ASSIGN_REQUEST_VEHICLE':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $iVehicleID = intval($_REQUEST['vehicleId'] ?? 0);
        $iDriverID = intval($_REQUEST['driverId'] ?? 0);
        $iFleet_StationID = intval($_REQUEST['stationID'] ?? $_REQUEST['stationId'] ?? 0);
        $iVendorID = intval($_REQUEST['vendorID'] ?? $_REQUEST['vendorId'] ?? 0);
        $vRemarks = db_input($_REQUEST['remarks'] ?? '');
        $vComments = db_input($_REQUEST['comment'] ?? '');

        // Validate required inputs
        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "Booking ID is required"],
                "statusCode" => 400
            ]);
            exit;
        }

        if ($iVehicleID <= 0) {
            echo json_encode([
                "error" => ["message" => "Vehicle is required"],
                "statusCode" => 400
            ]);
            exit;
        }

        if ($iDriverID <= 0) {
            echo json_encode([
                "error" => ["message" => "Driver is required"],
                "statusCode" => 400
            ]);
            exit;
        }

        // Station and vendor are optional; validate only when provided
        if ($iFleet_StationID > 0) {
            $stationExists = intval(GetXFromYID(
                "SELECT iFlt_StationID FROM fleet_station WHERE iFlt_StationID = $iFleet_StationID AND cStatus = 'A'"
            ));
            if ($stationExists <= 0) {
                echo json_encode([
                    "error" => ["message" => "Station not found or inactive"],
                    "statusCode" => 404
                ]);
                exit;
            }
        }

        if ($iVendorID > 0) {
            $vendorExists = intval(GetXFromYID(
                "SELECT iVendorID FROM vendor WHERE iVendorID = $iVendorID AND cStatus = 'A'"
            ));
            if ($vendorExists <= 0) {
                echo json_encode([
                    "error" => ["message" => "Vendor not found or inactive"],
                    "statusCode" => 404
                ]);
                exit;
            }
        }

        // Vendor must belong to the selected station when both are provided
        if ($iVendorID > 0 && $iFleet_StationID > 0) {
            $vendorAtStation = intval(GetXFromYID(
                "SELECT COUNT(*) FROM vendor_station_assoc
                 WHERE iVendorID = $iVendorID AND iFlt_StationID = $iFleet_StationID"
            ));
            if ($vendorAtStation <= 0) {
                echo json_encode([
                    "error" => ["message" => "Vendor does not belong to the selected station"],
                    "statusCode" => 400
                ]);
                exit;
            }
        }

        // Vendor users can only assign their own vendor
        $userVendorID = getVendorIDForUser($user_id);
        if ($userVendorID > 0 && $iVendorID > 0 && $userVendorID !== $iVendorID) {
            echo json_encode([
                "error" => ["message" => "Access denied"],
                "statusCode" => 403
            ]);
            exit;
        }
        if ($userVendorID > 0 && $iFleet_StationID > 0) {
            $userStations = getVendorUserStations($user_id);
            if (!empty($userStations) && !in_array($iFleet_StationID, $userStations)) {
                echo json_encode([
                    "error" => ["message" => "Access denied"],
                    "statusCode" => 403
                ]);
                exit;
            }
        }

        // Check if booking exists and is active
        $bookingCheckSql = "SELECT iFleet_BookingID, vName, vMobileNo, vPickUpTime, vPickUpLocation, vBookingCode, iFleet_StationID, iVendorID, iVehicleID, iDriverID, vComments, iVenChartType, cDisposal
                           FROM fleet_booking 
                           WHERE iFleet_BookingID = $iFleet_BookingID AND cStatus = 'A' LIMIT 1";
        $bookingCheckRes = sql_query($bookingCheckSql);

        if (sql_num_rows($bookingCheckRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found or cancelled"],
                "statusCode" => 404
            ]);
            exit;
        }

        $bookingData = sql_fetch_assoc($bookingCheckRes);
        $disposalFlag = strtoupper(trim((string)($bookingData['cDisposal'] ?? 'N')));
        $isDisposal = ($disposalFlag === 'Y' || $disposalFlag === '1' || $disposalFlag === 'YES' || $disposalFlag === 'TRUE');
        if (!$isDisposal && intval($bookingData['iVenChartType'] ?? 0) === 0) {
            echo json_encode([
                "error" => ["message" => "Chart type is required before assigning a vehicle"],
                "statusCode" => 400
            ]);
            exit;
        }

        // Check if vehicle exists and is active
        $vehicleCheckSql = "SELECT v.iVehicleID, v.vRnum, v.iVendorID, vc.vName as categoryName 
                           FROM vehicle v 
                           LEFT JOIN vehicle_category vc ON v.iCatID = vc.iVCatID 
                           WHERE v.iVehicleID = $iVehicleID AND v.cStatus = 'A' LIMIT 1";
        $vehicleCheckRes = sql_query($vehicleCheckSql);

        if (sql_num_rows($vehicleCheckRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Vehicle not found or inactive"],
                "statusCode" => 404
            ]);
            exit;
        }

        $vehicleData = sql_fetch_assoc($vehicleCheckRes);

        // Check if driver exists and is active
        $driverCheckSql = "SELECT iDriverID, vName, vMobileNum, vDeviceToken, iVendorID FROM driver 
                          WHERE iDriverID = $iDriverID AND cStatus = 'A' LIMIT 1";
        $driverCheckRes = sql_query($driverCheckSql);

        if (sql_num_rows($driverCheckRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Driver not found or inactive"],
                "statusCode" => 404
            ]);
            exit;
        }

        $driverData = sql_fetch_assoc($driverCheckRes);

        // Vehicle and driver must belong to the selected station when station is provided
        if ($iFleet_StationID > 0) {
            $vehicleAtStation = intval(GetXFromYID(
                "SELECT COUNT(*) FROM vehicle_station_assoc
                 WHERE iVehicleID = $iVehicleID AND iFlt_StationID = $iFleet_StationID"
            ));
            if ($vehicleAtStation <= 0) {
                echo json_encode([
                    "error" => ["message" => "Vehicle does not belong to the selected station"],
                    "statusCode" => 400
                ]);
                exit;
            }

            $driverAtStation = intval(GetXFromYID(
                "SELECT COUNT(*) FROM driver_station_assoc
                 WHERE iDriverID = $iDriverID AND iFlt_StationID = $iFleet_StationID"
            ));
            if ($driverAtStation <= 0) {
                echo json_encode([
                    "error" => ["message" => "Driver does not belong to the selected station"],
                    "statusCode" => 400
                ]);
                exit;
            }
        }

        // Vehicle and driver should match the selected vendor when vendor is provided
        if ($iVendorID > 0) {
            if (intval($vehicleData['iVendorID'] ?? 0) > 0 && intval($vehicleData['iVendorID']) !== $iVendorID) {
                echo json_encode([
                    "error" => ["message" => "Vehicle does not belong to the selected vendor"],
                    "statusCode" => 400
                ]);
                exit;
            }
            if (intval($driverData['iVendorID'] ?? 0) > 0 && intval($driverData['iVendorID']) !== $iVendorID) {
                echo json_encode([
                    "error" => ["message" => "Driver does not belong to the selected vendor"],
                    "statusCode" => 400
                ]);
                exit;
            }
        }

        // Check if vehicle is already assigned to another booking at the same time
        $conflictCheckSql = "SELECT iFleet_BookingID, vName FROM fleet_booking 
                            WHERE iVehicleID = $iVehicleID 
                            AND iFleet_BookingID != $iFleet_BookingID 
                            AND cStatus = 'A' 
                            AND vPickUpTime = '" . db_input($bookingData['vPickUpTime']) . "'";
        $conflictCheckRes = sql_query($conflictCheckSql);

        if (sql_num_rows($conflictCheckRes) > 0) {
            $conflictData = sql_fetch_assoc($conflictCheckRes);
            echo json_encode([
                "error" => [
                    "message" => "Vehicle is already assigned to another booking at the same time",
                    "conflictBooking" => [
                        "bookingId" => intval($conflictData['iFleet_BookingID']),
                        "passengerName" => db_output2($conflictData['vName'])
                    ]
                ],
                "statusCode" => 409
            ]);
            exit;
        }

        // Check if driver is already assigned to another booking at the same time
        $driverConflictSql = "SELECT fb.iFleet_BookingID, fb.vName FROM fleet_booking fb
                             WHERE fb.iDriverID = $iDriverID 
                             AND fb.iFleet_BookingID != $iFleet_BookingID 
                             AND fb.cStatus = 'A' 
                             AND fb.vPickUpTime = '" . db_input($bookingData['vPickUpTime']) . "'";
        $driverConflictRes = sql_query($driverConflictSql);

        if (sql_num_rows($driverConflictRes) > 0) {
            $driverConflictData = sql_fetch_assoc($driverConflictRes);
            echo json_encode([
                "error" => [
                    "message" => "Driver is already assigned to another booking at the same time",
                    "conflictBooking" => [
                        "bookingId" => intval($driverConflictData['iFleet_BookingID']),
                        "passengerName" => db_output2($driverConflictData['vName'])
                    ]
                ],
                "statusCode" => 409
            ]);
            exit;
        }

        $dtNow = NOW;
        $updateParts = [
            "iVehicleID = $iVehicleID",
            "iDriverID = $iDriverID",
            "iVehAssignedBy = $user_id",
            "dtVehAssigned = '$dtNow'",
            "vComments = '$vComments'"
        ];
        if ($iFleet_StationID > 0) {
            $updateParts[] = "iFleet_StationID = $iFleet_StationID";
        }
        if ($iVendorID > 0) {
            $updateParts[] = "iVendorID = $iVendorID";
        }
        $updateSql = "UPDATE fleet_booking SET " . implode(", ", $updateParts) . "
                     WHERE iFleet_BookingID = $iFleet_BookingID AND cStatus = 'A'";

        $updateResult = sql_query($updateSql);

        if (!$updateResult) {
            echo json_encode([
                "error" => ["message" => "Failed to assign vehicle and driver to booking"],
                "statusCode" => 500
            ]);
            exit;
        } else {
            $assignNew = [
                'iVehicleID' => $iVehicleID,
                'iDriverID' => $iDriverID,
                'vComments' => $_REQUEST['comment'] ?? '',
            ];
            $assignFields = [
                ['col' => 'iVehicleID', 'label' => 'vehicle', 'lookup' => 'vehicle'],
                ['col' => 'iDriverID', 'label' => 'driver', 'lookup' => 'driver'],
                ['col' => 'vComments', 'label' => 'comment'],
            ];
            if ($iFleet_StationID > 0) {
                $assignNew['iFleet_StationID'] = $iFleet_StationID;
                $assignFields[] = ['col' => 'iFleet_StationID', 'label' => 'station', 'lookup' => 'station'];
            }
            if ($iVendorID > 0) {
                $assignNew['iVendorID'] = $iVendorID;
                $assignFields[] = ['col' => 'iVendorID', 'label' => 'vendor', 'lookup' => 'vendor'];
            }
            queueFleetBookingDatChanges($iFleet_BookingID, $user_id, $bookingData, $assignNew, $assignFields);

            $vMobileNo = $bookingData['vMobileNo'] ?? '';
            $vName = db_output2($bookingData['vName']) ?? '';
            $vPickUpLocation = db_output2($bookingData['vPickUpLocation']) ?? '';
            $pickup_time = !empty($bookingData['vPickUpTime']) ? date('H:i', strtotime($bookingData['vPickUpTime'])) : '';
            $dtAdded = NOW;
            $booking_code = $bookingData['vBookingCode'] ?? '';
            $isAfterPickupTime = !empty($bookingData['vPickUpTime']) && strtotime($bookingData['vPickUpTime']) < strtotime($dtNow);

            // Send WhatsApp and SMS to customer only if assignment is before pickup time
            if (!$isAfterPickupTime) {
                SendVehAllocationMessage($vMobileNo, db_input($vName), db_input($driverData['vName']), $vehicleData['vRnum'], $vPickUpLocation, $pickup_time, $booking_code);

                $message = urlencode('Hello ' . $vName . ', A driver has been assigned for your scheduled pickup. Driver Name: ' . db_output2($driverData['vName']) . ' Vehicle Number: ' . $vehicleData['vRnum'] . ' Driver Contact07314852425 Pickup Location: ' . $vPickUpLocation . ' Pickup Time: ' . $pickup_time . ' Verification code: ' . $booking_code . ' Please share the verification code with the driver. Thank you. Team Deltin');
                $templateid = '1777178523553471982';
                $to = $vMobileNo;
                if (strlen($to) == 10)
                    $to = '91' . $to;
                $sms_response = SendSmsCurl2($templateid, $to, $message);

                sql_query("
        INSERT INTO fleet_communication (cType, vCode, vMobile, cMode, dtCreated, iUserAdded)VALUES ('C', '+91', '$vMobileNo', 'WA', '$dtAdded', $user_id)
");
                sql_query("
        INSERT INTO fleet_communication (cType, vCode, vMobile, cMode, dtCreated, iUserAdded)VALUES ('C', '+91', '$vMobileNo', 'S', '$dtAdded', $user_id)
");
            }
            LogVehicleAllocated($iFleet_BookingID, $iVehicleID, $iDriverID, $vName, $user_id);
            
            // Send FCM notification to driver
            $deviceToken = $driverData['vDeviceToken'] ?? '';
            $phoneNo = $driverData['vMobileNum'] ?? '';
            $vNotifiText = "New trip assigned: Pick up " . db_input($vName) . " from " . $vPickUpLocation . " at " . $pickup_time;
            
            // Create notification record in database
            if (!empty($deviceToken)) {
                createNotification1($iDriverID, $deviceToken, $phoneNo, $iFleet_BookingID, $vNotifiText);
                
                // Send FCM push notification
                $title = "Trip Assigned";
                $body = "Pick up " . db_input($vName) . " from " . $vPickUpLocation . " at " . $pickup_time;
                sendFcmNotification2($deviceToken, $iFleet_BookingID, $title, $body);
            }
        }

        // Log vehicle allocation


        // $assocCheckSql = "SELECT iDVAssocID FROM driver_vehicle_assoc 
        //                  WHERE iDriverID = $iDriverID 
        //                  AND iVehicleID = $iVehicleID 
        //                  AND cStatus = 'A' 
        //                  AND dtAssigned_To IS NULL";
        // $assocCheckRes = sql_query($assocCheckSql);

        // if (sql_num_rows($assocCheckRes) == 0) {
        //     // Create new driver-vehicle association
        //     $iDVAssocID = NextID('iDVAssocID', 'driver_vehicle_assoc');
        //     $assocInsertSql = "INSERT INTO driver_vehicle_assoc 
        //                       (iDVAssocID, iDriverID, iVehicleID, dtAssigned_From, dtAdded, iAdded_UserID, cStatus)
        //                       VALUES 
        //                       ($iDVAssocID, $iDriverID, $iVehicleID, '" . db_input($dtNow) . "', '" . db_input($dtNow) . "', $user_id, 'A')";

        //     $assocResult = sql_query($assocInsertSql);
        //     if (!$assocResult) {
        //         error_log("Warning: Failed to create driver-vehicle association for Driver ID: $iDriverID, Vehicle ID: $iVehicleID");
        //     }
        // }

        $assignResponse = [
            "message" => "Vehicle and driver assigned successfully"
        ];
        require_once __DIR__ . '/ft_app_booking.php';
        $appSync = pushFleetBookingToApp($iFleet_BookingID);
        if (empty($appSync['ok']) && ($appSync['message'] ?? '') !== 'Not an app request') {
            $assignResponse['appSync'] = $appSync['message'] ?? 'App update failed';
        } elseif (($appSync['message'] ?? '') === 'App request updated') {
            $assignResponse['appSync'] = 'updated';
        }
        echo json_encode([
            "data" => $assignResponse,
            "statusCode" => 200
        ]);
        break;




    // ===================== CASE: RESENT_OTP =====================
    case 'RESENT_OTP':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);

        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "Booking ID is required"],
                "statusCode" => 400
            ]);
            exit;
        }

        $bookingCheckSql = "SELECT fb.iFleet_BookingID, fb.vName, fb.vMobileNo, fb.vPickUpTime, fb.vPickUpLocation,
                                   fb.vBookingCode, fb.iVehicleID, fb.iDriverID,
                                   v.vRnum, d.vName AS driverName, d.vMobileNum, d.vDeviceToken
                            FROM fleet_booking fb
                            LEFT JOIN vehicle v ON fb.iVehicleID = v.iVehicleID
                            LEFT JOIN driver d ON fb.iDriverID = d.iDriverID
                            WHERE fb.iFleet_BookingID = $iFleet_BookingID AND fb.cStatus = 'A'
                            LIMIT 1";
        $bookingCheckRes = sql_query($bookingCheckSql);

        if (sql_num_rows($bookingCheckRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found or cancelled"],
                "statusCode" => 404
            ]);
            exit;
        }

        $bookingData = sql_fetch_assoc($bookingCheckRes);
        $iVehicleID = intval($bookingData['iVehicleID'] ?? 0);
        $iDriverID = intval($bookingData['iDriverID'] ?? 0);

        if ($iVehicleID <= 0 || $iDriverID <= 0) {
            echo json_encode([
                "error" => ["message" => "Vehicle and driver must be assigned before resenting OTP"],
                "statusCode" => 400
            ]);
            exit;
        }

        if (empty($bookingData['vRnum']) || empty($bookingData['driverName'])) {
            echo json_encode([
                "error" => ["message" => "Assigned vehicle or driver not found"],
                "statusCode" => 404
            ]);
            exit;
        }

        $vMobileNo = $bookingData['vMobileNo'] ?? '';
        $vName = db_output2($bookingData['vName']) ?? '';
        $vPickUpLocation = db_output2($bookingData['vPickUpLocation']) ?? '';
        $pickup_time = !empty($bookingData['vPickUpTime']) ? date('H:i', strtotime($bookingData['vPickUpTime'])) : '';
        $booking_code = $bookingData['vBookingCode'] ?? '';
        $dtAdded = NOW;

        if (empty($vMobileNo)) {
            echo json_encode([
                "error" => ["message" => "Passenger mobile number not found"],
                "statusCode" => 400
            ]);
            exit;
        }

        if (empty($booking_code)) {
            echo json_encode([
                "error" => ["message" => "Booking OTP/code not found"],
                "statusCode" => 400
            ]);
            exit;
        }

        // Resend WhatsApp allocation message (includes booking OTP/code)
        SendVehAllocationMessage(
            $vMobileNo,
            db_input($vName),
            db_input($bookingData['driverName']),
            $bookingData['vRnum'],
            $vPickUpLocation,
            $pickup_time,
            $booking_code
        );

        // Send SMS
        $message = urlencode('Hello ' . $vName . ', A driver has been assigned for your scheduled pickup. Driver Name: ' . db_output2($bookingData['driverName']) . ' Vehicle Number: ' . $bookingData['vRnum'] . ' Driver Contact07314852425 Pickup Location: ' . $vPickUpLocation . ' Pickup Time: ' . $pickup_time . ' Verification code: ' . $booking_code . ' Please share the verification code with the driver. Thank you. Team Deltin');
        $templateid = '1777178523553471982';
        $to = $vMobileNo;
        if (strlen($to) == 10)
            $to = '91' . $to;
        $sms_response = SendSmsCurl2($templateid, $to, $message);

        sql_query("
            INSERT INTO fleet_communication (cType, vCode, vMobile, cMode, dtCreated, iUserAdded)
            VALUES ('C', '+91', '$vMobileNo', 'WA', '$dtAdded', $user_id)
        ");
        sql_query("
            INSERT INTO fleet_communication (cType, vCode, vMobile, cMode, dtCreated, iUserAdded)
            VALUES ('C', '+91', '$vMobileNo', 'S', '$dtAdded', $user_id)
        ");

        // Resend FCM notification to driver
        $deviceToken = $bookingData['vDeviceToken'] ?? '';
        $phoneNo = $bookingData['vMobileNum'] ?? '';
        $vNotifiText = "New trip assigned: Pick up " . db_input($vName) . " from " . $vPickUpLocation . " at " . $pickup_time;

        if (!empty($deviceToken)) {
            createNotification1($iDriverID, $deviceToken, $phoneNo, $iFleet_BookingID, $vNotifiText);

            $title = "Trip Assigned";
            $body = "Pick up " . db_input($vName) . " from " . $vPickUpLocation . " at " . $pickup_time;
            sendFcmNotification2($deviceToken, $iFleet_BookingID, $title, $body);
        }

        echo json_encode([
            "data" => [
                "message" => "OTP resent successfully",
                "bookingId" => $iFleet_BookingID
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE: SEND_TRIP_DATA =====================
    case 'SEND_TRIP_DATA':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);

        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "bookingId missing or invalid"],
                "statusCode" => 400
            ]);
            exit;
        }
        $PAUSE_REASON_ARR = GetXArrFromYID("SELECT iReasonID,vName FROM pause_reasons", "3");
        // Fetch comprehensive trip data for sending
        $tripDataSql = "
            SELECT 
                fb.iFleet_BookingID,
                fb.vName as passengerName,
                fb.vMobileNo as passengerMobile,
                fb.cBookingFor,
                fb.vPickUpLocation,
                fb.vDropLocation,
                fb.vPickUpTime,
                fb.tReturnTime,
                fb.vInstructions,
                fb.vRemarks,
                fb.iPax,
                fb.iBaggage,
                fb.cType as tripStatus,
                fb.vBookingCode,
                fb.iBookedBy,
                fb.vBookedBy,
                fbc.vName as bookingCategoryName,
                p.vName as propertyName,
                s.vName as bookedByName,
                s.vMobile as bookedByMobile,
                vc.vName as vehicleCategoryName,
                v.vRnum as vehicleRegNo,
                vcat.vName as assignedVehicleCategoryName,
                dr.vName as driverName,
                dr.vMobileNum as driverMobile,
                dr.iType as driverType,
                g.vName as guestName,
                g.vMobileNo as guestMobile,
                fs.vName as staffName,
                d.vName as departmentName
            FROM fleet_booking fb
            LEFT JOIN fleet_bookingcategory fbc ON fb.iFleet_BKCatID = fbc.iFleet_BkCatID
            LEFT JOIN property p ON fb.iPropertyID = p.iPropertyID
            LEFT JOIN fleet_staff s ON fb.iBookedBy = s.iFStaffID
            LEFT JOIN vehicle_category vc ON fb.iVehicleCatID = vc.iVCatID
            LEFT JOIN vehicle v ON fb.iVehicleID = v.iVehicleID AND v.cStatus = 'A'
            LEFT JOIN vehicle_category vcat ON v.iCatID = vcat.iVCatID AND vcat.cStatus = 'A'
            LEFT JOIN driver dr ON fb.iDriverID = dr.iDriverID AND dr.cStatus = 'A'
            LEFT JOIN guest g ON fb.iGuestID = g.iGuestID AND g.cStatus = 'A'
            LEFT JOIN fleet_staff fs ON fb.iFStaffID = fs.iFStaffID AND fs.cStatus = 'A'
            LEFT JOIN department d ON fs.iDepartmentID = d.iDepartmentID AND d.cStatus = 'A'
            WHERE fb.iFleet_BookingID = $iFleet_BookingID AND fb.cStatus != 'X'
            LIMIT 1
        ";

        $tripDataRes = sql_query($tripDataSql);

        if (sql_num_rows($tripDataRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Trip data not found"],
                "statusCode" => 404
            ]);
            exit;
        }

        $tripData = sql_fetch_assoc($tripDataRes);

        // First get all booking log entries
        $bookingLogSql = "
            SELECT 
                bl.iLogID,
                bl.iFleet_BookingID,
                bl.cRefType,
                bl.dtAdded,
                bl.iUserID as driverID,
                bl.iPauseTypeID,
                bl.vNotes,
                d.vName as driverName,
                d.vMobileNum as driverMobile
            FROM fleet_booking_log bl
            LEFT JOIN driver d ON bl.iUserID = d.iDriverID AND d.cStatus = 'A'
            WHERE bl.iFleet_BookingID = $iFleet_BookingID
            ORDER BY bl.dtAdded ASC
        ";

        $bookingLogRes = sql_query($bookingLogSql);
        $tripStages = [];

        while ($logRow = sql_fetch_assoc($bookingLogRes)) {
            $stageStatus = $logRow['cRefType'];
            $stageName = isset($FL_LOG_STATUS_ARR[$stageStatus]) ? $FL_LOG_STATUS_ARR[$stageStatus] : 'Unknown Stage';
            $driverName = db_output2($logRow['driverName'] ?? '');
            $passengerName = db_output2($tripData['passengerName'] ?? '');

            // Create descriptive message starting with driver name (like in the image)
            $description = '';
            switch ($stageStatus) {
                case 'S':
                    $description = "$driverName started the trip";
                    break;
                case 'G':
                    $description = "$driverName picked up $passengerName";
                    break;
                case 'P':
                    // For pause entries, get pause reason and notes from fleet_booking_log
                    $pauseReason = '';
                    $pauseNotes = '';

                    // Get pause reason from current log entry if iPauseTypeID exists
                    if (!empty($logRow['iPauseTypeID']) && intval($logRow['iPauseTypeID']) > 0) {
                        // $pauseReasonSql = "SELECT vName FROM pause_reasons WHERE iReasonID = " . intval($logRow['iPauseTypeID']) . " AND cStatus = 'A' LIMIT 1";
                        // $pauseReasonRes = sql_query($pauseReasonSql);
                        // if (sql_num_rows($pauseReasonRes) > 0) {
                        //     $pauseReasonRow = sql_fetch_assoc($pauseReasonRes);
                        //     $pauseReason = db_output2($pauseReasonRow['vName'] ?? '');
                        // }
                        $pauseReasonRes = isset($PAUSE_REASON_ARR[$logRow['iPauseTypeID']]) ? db_output2($PAUSE_REASON_ARR[$logRow['iPauseTypeID']]) : '';
                    }

                    // Get pause notes from current log entry
                    if (!empty($logRow['vNotes'])) {
                        $pauseNotes = db_output2($logRow['vNotes']);
                    }

                    if (!empty($pauseReasonRes)) {
                        $description = "$driverName paused the trip due to $pauseReasonRes";
                        if (!empty($pauseNotes)) {
                            $description .= " ($pauseNotes)";
                        }
                    } else {
                        $description = "$driverName paused the trip";
                        if (!empty($pauseNotes)) {
                            $description .= " ($pauseNotes)";
                        }
                    }
                    break;
                case 'R':
                    $description = "$driverName resumed back the trip";
                    break;
                case 'C':
                    $description = "$driverName dropped $passengerName";
                    break;
                default:
                    $description = "$driverName performed $stageName";
                    break;
            }

            $tripStages[] = [
                'logId' => intval($logRow['iLogID']),
                'stageCode' => $stageStatus,
                'stageName' => $stageName,
                'description' => $description,
                'dateTime' => !empty($logRow['dtAdded']) ? date('d/m/Y H:i', strtotime($logRow['dtAdded'])) : ''
            ];
        }

        // Calculate simple pause count for display
        $pauseCount = 0;
        $actualPickupDateTime = '';
        $actualDropDateTime = '';
        foreach ($tripStages as $stage) {
            if ($stage['stageCode'] === 'P') {
                $pauseCount++;
            }
            if ($stage['stageCode'] === 'G' && empty($actualPickupDateTime)) {
                $actualPickupDateTime = $stage['dateTime'];
            }
            if ($stage['stageCode'] === 'C') {
                $actualDropDateTime = $stage['dateTime'];
            }
        }


        $completedTripData = [
            'tripStatus' => $tripData['tripStatus'],
            'tripStatusText' => isset($FLEET_TRIP_STATUS[$tripData['tripStatus']]) ? $FLEET_TRIP_STATUS[$tripData['tripStatus']] : '',
            'fullName' => db_output2($tripData['passengerName'] ?? ''),
            'guestStaffType' => $tripData['cBookingFor'] === 'G' ? 'Guest' : 'Staff',
            'passengerMobile' => db_output2($tripData['passengerMobile'] ?? ''),
            'bags' => sprintf('%02d', intval($tripData['iBaggage'] ?? 0)),
            'pax' => sprintf('%02d', intval($tripData['iPax'] ?? 0)),
            'bookingCode' => (!empty($tripData['vBookingCode'])) ? db_output2($tripData['vBookingCode']) : 'N/A',
            'bookedBy' => (intval($tripData['iBookedBy'] ?? 0) > 0)
                ? db_output2($tripData['bookedByName'] ?? '')
                : '',
            'instructionsBy' => db_output2($tripData['vBookedBy'] ?? ''),
            'category' => db_output2($tripData['bookingCategoryName'] ?? ''),
            'pickupDateTime' => $actualPickupDateTime,
            'dropDateTime' => $actualDropDateTime,
            'pickupFrom' => db_output2($tripData['vPickUpLocation'] ?? ''),
            'dropTo' => db_output2($tripData['vDropLocation'] ?? ''),
            'pickedupBy' => [
                'name' => db_output2($tripData['driverName'] ?? ''),
                'mobile' => db_output2($tripData['driverMobile'] ?? ''),
                'type' => isset($VEHICLE_DRIVER_TYPE[intval($tripData['driverType'] ?? 0)]) ?
                    $VEHICLE_DRIVER_TYPE[intval($tripData['driverType'])] : 'Driver'
            ],
            'vehicle' => [
                'type' => db_output2($tripData['assignedVehicleCategoryName'] ?? $tripData['vehicleCategoryName'] ?? ''),
                'regNo' => db_output2($tripData['vehicleRegNo'] ?? ''),
                'fullDetails' => db_output2($tripData['vehicleRegNo'] ?? '') . ' | ' .
                    db_output2($tripData['assignedVehicleCategoryName'] ?? $tripData['vehicleCategoryName'] ?? '')
            ],
            'tripPaused' => sprintf('%02d', $pauseCount),
            'remarks' => db_output2($tripData['vRemarks'] ?? 'N/A'),
            'instructions' => db_output2($tripData['vInstructions'] ?? 'N/A'),
            'bookingId' => intval($tripData['iFleet_BookingID']),
            'propertyName' => db_output2($tripData['propertyName'] ?? ''),
            'departmentName' => db_output2($tripData['departmentName'] ?? '')
        ];

        echo json_encode([
            "data" => [
                "tripData" => $completedTripData,
                "tripStages" => $tripStages
            ],
            "statusCode" => 200
        ]);
        break;
    case 'ADD_ONLOAD':
        // $FLEET_BOOKED_BY = GetXArrFromYID("SELECT iUserID, vName from users where cStatus='A' ORDER BY vName", "3");
        $BOOKING_CAT = GetXArrFromYID("SELECT iFleet_BkCatID, vName from fleet_bookingcategory where cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_PURPOSE = GetXArrFromYID("SELECT iFleet_TrvPurID, vName from fleet_travelpurpose where cStatus='A' ORDER BY iRank", "3");
        $TRAVEL_TYPE = sql_query("SELECT iFleet_TrvTypeID, iFleet_TrvPurID, vName from fleet_traveltype where cStatus='A' ORDER BY iRank", "TRAVEL_TYPE");
        $PROPERTY_ARR = sql_query("SELECT iPropertyID, vName,vLat,vLong from property where cStatus='A' ORDER BY iRank");
        $MAX_PAX = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_BK_MAX_PAX'");
        $MAX_BAG = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_BK_MAX_BAG'");
        $VEH_CAT = GetXArrFromYID("SELECT iVCatID, vName from vehicle_category where cStatus='A' AND cType IN ('B','F') ORDER BY iRank", "3");
        // $STAFF_CAT = GetXArrFromYID("SELECT iVCatID, vName from vehicle_category where cStatus='A' AND cType IN ('B','F') ORDER BY iRank", "3");
        $STAFF_DEPT = GetXArrFromYID("SELECT iDepartmentID, vName from department where cStatus='A' ORDER BY iRank", "3");
        $STAFF_ARR = sql_query("SELECT iFStaffID, vName, iDepartmentID, vMobile, iUserID from fleet_staff where cStatus='A' ORDER BY vName");
        $GUEST_ARR = sql_query("SELECT iGuestID, vName, vMobileNo from guest where cStatus='A' ORDER BY vName");
        $LOC_ARR = GetXArrFromYID("SELECT iFleet_LocationID, vName from fleet_location where cStatus='A' ORDER BY iRank", "3");
        // $staffThreshold = GetXFromYID("SELECT vValue from sys_settings where vCode = 'FT_STAFFREQ_THRESHOLD'");
        // $staffThreshold = intval($staffThreshold) > 0 ? intval($staffThreshold) : 0;
        $level = GetXFromYID("SELECT iLevel FROM users WHERE iUserID = $user_id");

        $staffThresholdRaw = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode = 'FT_STAFFREQ_THRESHOLD'");
        $staffThresholdArr = json_decode($staffThresholdRaw, true);
        $staffThreshold = $staffThresholdArr[$level] ?? 2;

        $fleetThresholdRaw = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode = 'FT_FLEETREQ_THRESHOLD'");
        $fleetThresholdArr = json_decode($fleetThresholdRaw, true);

        $fleetThreshold = $fleetThresholdArr[$level] ?? 2;


        $bookedForOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForOpt[] = ['id' => $id, 'name' => $name];
        }
        // $bookedByOpt = [['id' => 0, 'name' => 'Choose']];
        // foreach ($FLEET_BOOKED_BY as $id => $name) {
        //     $bookedByOpt[] = ['id' => $id, 'name' => $name];
        // }
        $bookingCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($BOOKING_CAT as $id => $name) {
            $bookingCatOpt[] = ['id' => intval($id), 'name' => $name];
        }
        // $travelPurposeOpt  = [['id' => 0, 'name' => 'Choose']];
        // foreach ($TRAVEL_PURPOSE as $id => $name) {
        //     $travelPurposeOpt[] = ['id' => intval($id), 'name' => $name];
        // }
        // $travelTypeOpt   = [['id' => 0, 'name' => 'Choose']];
        // while ($row = sql_fetch_assoc($TRAVEL_TYPE)) {
        //     $travelTypeOpt[] = ['id' => intval($row['iFleet_TrvTypeID']), 'name' => $row['vName'], 'purposeId' => intval($row['iFleet_TrvPurID'])];
        // }
        // Build merged Travel Purpose & Type array
        $travelPurposeTypeOpt = [];

        // First initialize purpose groups
        foreach ($TRAVEL_PURPOSE as $id => $name) {
            $travelPurposeTypeOpt[$id] = [
                'id' => intval($id),
                'name' => $name,
                'types' => []
            ];
        }

        while ($row = sql_fetch_assoc($TRAVEL_TYPE)) {
            $purposeId = intval($row['iFleet_TrvPurID']);
            if (isset($travelPurposeTypeOpt[$purposeId])) {
                $travelPurposeTypeOpt[$purposeId]['types'][] = [
                    'id' => intval($row['iFleet_TrvTypeID']),
                    'name' => $row['vName']
                ];
            }
        }

        // Reset array keys (remove gaps)
        $travelPurposeTypeOpt = array_values($travelPurposeTypeOpt);

        $propertyOpt = [['id' => 0, 'name' => 'Choose', 'lat' => '', 'long' => '']];
        while ($row = sql_fetch_assoc($PROPERTY_ARR)) {
            $propertyOpt[] = [
                'id' => intval($row['iPropertyID']),
                'name' => $row['vName'],
                'lat' => $row['vLat'],
                'long' => $row['vLong'],

            ];
        }
        // Extract numeric values (assuming $MAX_PAX and $MAX_BAG return associative array)
        // $maxPaxValue = $MAX_PAX;
        // $maxBagValue = $MAX_BAG;

        // Create arrays 0 to max values (or at least 0 if no limit)
        $paxOpt = ($MAX_PAX > 0) ? range(1, intval($MAX_PAX)) : [0];
        $baggageOpt = ($MAX_BAG > 0) ? range(0, intval($MAX_BAG)) : [0];

        $vehiCatOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($VEH_CAT as $id => $name) {
            $vehiCatOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $tripTypeArr = [];
        foreach ($FLEET_TRAVEL_TYPE as $id => $name) {
            $tripTypeArr[] = ['id' => intval($id), 'name' => $name];
        }
        $staffDeptOpt = [['id' => 0, 'name' => 'Choose']];
        foreach ($STAFF_DEPT as $id => $name) {
            $staffDeptOpt[] = ['id' => intval($id), 'name' => $name];
        }
        $staffOpt = [];
        while ($row = sql_fetch_assoc($STAFF_ARR)) {
            // Check if staff member is logged in user
            $staffUserID = intval($row['iUserID'] ?? 0);
            $isLoggedin = false;

            if ($staffUserID > 0 && $staffUserID == $user_id) {
                $isLoggedin = true;
            }

            $staffOpt[] = [
                'id' => intval($row['iFStaffID']),
                'name' => $row['vName'],
                'mobile' => $row['vMobile'],
                'departmentId' => intval($row['iDepartmentID']),
                'isLoggedin' => $isLoggedin
            ];
        }
        $guestOpts = [];
        while ($row = sql_fetch_assoc($GUEST_ARR)) {
            $guestOpts[] = [
                'id' => intval($row['iGuestID']),
                'name' => $row['vName'],
                'mobile' => $row['vMobileNo']
            ];
        }

        $locOpts = [['id' => 0, 'name' => 'Choose']];
        foreach ($LOC_ARR as $id => $name) {
            $locOpts[] = ['id' => intval($id), 'name' => $name];
        }

        // Get filter parameters
        $filterTripStatus = $_REQUEST['filterTripStatus'] ?? '';
        $filterBookedFor = $_REQUEST['filterBookedFor'] ?? '';
        $filterTripType = $_REQUEST['filterTripType'] ?? '';
        $filterVehicleCategory = intval($_REQUEST['filterVehicleCategory'] ?? 0);
        $filterFromDateTime = $_REQUEST['fromDateTime'] ?? '';
        $filterToDateTime = $_REQUEST['toDateTime'] ?? '';

        // Create filter option arrays
        $tripStatusFilterOpt = [['id' => '', 'name' => 'All']];
        foreach ($FLEET_TRIP_STATUS as $id => $name) {
            $tripStatusFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $bookedForFilterOpt = [['id' => '', 'name' => 'All']];
        foreach ($FLEET_BOOKING_FOR as $id => $name) {
            $bookedForFilterOpt[] = ['id' => $id, 'name' => $name];
        }

        $tripTypeFilterOpt = [
            ['id' => '', 'name' => 'All'],
            ['id' => 'Assigned', 'name' => 'Assigned'],
            ['id' => 'Unassigned', 'name' => 'Unassigned'],
            ['id' => 'VendorAssigned', 'name' => 'Vendor Assigned'],
            ['id' => 'Delayed', 'name' => 'Delayed'],
            ['id' => 'Cancelled', 'name' => 'Cancelled']
        ];

        $vehicleCategoryFilterOpt = [['id' => 0, 'name' => 'All']];
        foreach ($VEH_CAT as $id => $name) {
            $vehicleCategoryFilterOpt[] = ['id' => intval($id), 'name' => $name];
        }

        $vendorStationOpts = getFleetVendorStationOpts();

        $optArr = [
            "bookedForOpt" => $bookedForOpt,
            "bookedByOpt" => getFleetBookedByNames(),
            "bookingCatOpt" => $bookingCatOpt,
            "travelPurposeOpt" => $travelPurposeTypeOpt,
            "propertyOpt" => $propertyOpt,
            "paxOpt" => $paxOpt,
            "baggageOpt" => $baggageOpt,
            "vehiCatOpt" => $vehiCatOpt,
            "tripTypeArr" => $tripTypeArr,
            "staffDeptOpt" => $staffDeptOpt,
            "staffOpt" => $staffOpt,
            "guestOpts" => $guestOpts,
            "tripStatusFilterOpt" => $tripStatusFilterOpt,
            "bookedForFilterOpt" => $bookedForFilterOpt,
            "tripTypeFilterOpt" => $tripTypeFilterOpt,
            "vehicleCategoryFilterOpt" => $vehicleCategoryFilterOpt,
            "locOpts" => $locOpts,
            "rateChartLocations" => fleetRateChartLocations(),
            "stationVendorOpt" => $vendorStationOpts['stationVendorOpt'],
            "vendorOpt" => $vendorStationOpts['vendorOpt']
            //  "staffFilterOpt" => array_merge([['id' => 0, 'name' => 'All']], array_map(function($staff) { return ['id' => $staff['id'], 'name' => $staff['name']]; }, $staffOpt)),
            // "guestFilterOpt" => array_merge([['id' => 0, 'name' => 'All']], array_map(function($guest) { return ['id' => $guest['id'], 'name' => $guest['name']]; }, $guestOpts))
        ];



        echo json_encode([
            "data" => [
                "optArr" => $optArr,
                "fleetThreshold" => $fleetThreshold,
                "staffThreshold" => $staffThreshold
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== CASE CANCEL_REQUEST =====================
    case 'CANCEL_REQUEST':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $reason = db_input($_REQUEST['reason'] ?? '');

        // Validate required parameter
        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => [
                    "message" => "Missing or invalid iFleet_BookingID parameter"
                ],
                "statusCode" => 400
            ]);
            exit;
        }
        // Validate reason length (max 255 characters)
        if (strlen($reason) > 255) {
            echo json_encode([
                "error" => [
                    "message" => "Reason must not exceed 255 characters"
                ],
                "statusCode" => 400
            ]);
            exit;
        }

        // Check if trip exists and is active
        $checkSql = "SELECT iFleet_BookingID FROM fleet_booking WHERE iFleet_BookingID = $iFleet_BookingID";
        $checkRes = sql_query($checkSql);

        if (sql_num_rows($checkRes) == 0) {
            echo json_encode([
                "error" => [
                    "message" => "Booking not found"
                ],
                "statusCode" => 404
            ]);
            exit;
        }

        $dtCancelled = NOW;
        $completeSql = "UPDATE fleet_booking SET 
                          cStatus = 'C',
                          iCancellationBy = $user_id,
                          vCancellationReason = '$reason',
                          dtCancelled = '$dtCancelled'
                        WHERE iFleet_BookingID=$iFleet_BookingID";

        if (sql_query($completeSql)) {



            if (sql_affected_rows() > 0) {
                $reasonText = trim((string)($_REQUEST['reason'] ?? ''));
                $cancelText = 'cancelled the booking';
                if ($reasonText !== '') {
                    $cancelText .= ' because ' . $reasonText;
                }
                queueFleetBookingDatText($iFleet_BookingID, $user_id, $cancelText);

                $cancelResponse = [
                    "message" => "Request marked as canceled",
                    "iFleet_BookingID" => $iFleet_BookingID
                ];
                require_once __DIR__ . '/ft_app_booking.php';
                $appSync = pushFleetBookingToApp($iFleet_BookingID);
                if (empty($appSync['ok']) && ($appSync['message'] ?? '') !== 'Not an app request') {
                    $cancelResponse['appSync'] = $appSync['message'] ?? 'App update failed';
                } elseif (($appSync['message'] ?? '') === 'App request updated') {
                    $cancelResponse['appSync'] = 'updated';
                }

                echo json_encode([
                    "data" => $cancelResponse,
                    "statusCode" => 200
                ]);
            } else {
                echo json_encode([
                    "error" => [
                        "message" => "Failed to mark request as canceled"
                    ],
                    "statusCode" => 500
                ]);
            }
        } else {
            echo json_encode([
                "error" => [
                    "message" => "Database error occurred while marking request as canceled"
                ],
                "statusCode" => 500
            ]);
        }
        break;

    case 'UPDATE_REMARKS_TO_DRIVERS':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $remarks = db_input($_REQUEST['remarks'] ?? '');

        // Validate required parameter
        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => [
                    "message" => "Missing or invalid iFleet_BookingID parameter"
                ],
                "statusCode" => 400
            ]);
            exit;
        }

        // Check if trip exists and is active
        $checkSql = "SELECT iFleet_BookingID FROM fleet_booking WHERE iFleet_BookingID = $iFleet_BookingID";
        $checkRes = sql_query($checkSql);

        if (sql_num_rows($checkRes) == 0) {
            echo json_encode([
                "error" => [
                    "message" => "Booking not found"
                ],
                "statusCode" => 404
            ]);
            exit;
        }

        $completeSql = "UPDATE fleet_booking SET 
                          vRemarks = '$remarks'
                        WHERE iFleet_BookingID=$iFleet_BookingID";

        if (sql_query($completeSql)) {

            echo json_encode([
                "data" => [
                    "message" => "Remark updated successfully",
                    "iFleet_BookingID" => $iFleet_BookingID
                ],
                "statusCode" => 200
            ]);
        } else {
            echo json_encode([
                "error" => [
                    "message" => "Database error occurred while updating remark"
                ],
                "statusCode" => 500
            ]);
        }
        break;

    case 'UPDATE_RATECHART_LOCATION':
        $iFleet_BookingID = intval($_REQUEST['bookingId']) ?? 0;
        $stationID = intval($_REQUEST['stationID']) ?? 0;
        $fleet_RateID = intval($_REQUEST['fleet_RateID']) ?? 0;

        // Validate required parameter
        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => [
                    "message" => "Missing or invalid iFleet_BookingID parameter"
                ],
                "statusCode" => 400
            ]);
            exit;
        }

        // Check if trip exists and is active
        $checkSql = "SELECT iFleet_BookingID FROM fleet_booking WHERE iFleet_BookingID = $iFleet_BookingID";
        $checkRes = sql_query($checkSql);

        if (sql_num_rows($checkRes) == 0) {
            echo json_encode([
                "error" => [
                    "message" => "Booking not found"
                ],
                "statusCode" => 404
            ]);
            exit;
        }
        // $kms = GetXFromYID("SELECT iKms FROM fleet_ratechart WHERE iFleet_StationID = $stationID AND iFleet_RateID = $fleet_RateID AND cStatus='A' AND '$NOW' BETWEEN dtApplicable_From AND dtApplicable_To LIMIT 1");
        $kms = 0;
        $completeSql = "UPDATE fleet_booking SET iFleet_StationID = $stationID, iFleet_RateID = $fleet_RateID,iActual_Kms='$kms' WHERE iFleet_BookingID=$iFleet_BookingID";

        if (sql_query($completeSql)) {
            if (sql_affected_rows() > 0) {
                echo json_encode([
                    "data" => [
                        "message" => "Updated successfully",
                        "iFleet_BookingID" => $iFleet_BookingID
                    ],
                    "statusCode" => 200
                ]);
            } else {
                echo json_encode([
                    "error" => [
                        "message" => "Failed to update remark"
                    ],
                    "statusCode" => 500
                ]);
            }
        } else {
            echo json_encode([
                "error" => [
                    "message" => "Database error occurred while updating remark"
                ],
                "statusCode" => 500
            ]);
        }
        break;

    case 'SAVE_CHART_LOCATION':
        $iFleet_BookingID = intval($_REQUEST['bookingId'] ?? 0);
        $chartType = intval($_REQUEST['chartType'] ?? ($_REQUEST['iVenChartType'] ?? 0));
        $locId = intval($_REQUEST['rateChartLocID'] ?? ($_REQUEST['iRateChartLocID'] ?? 0));

        if ($iFleet_BookingID <= 0) {
            echo json_encode([
                "error" => ["message" => "bookingId is required"],
                "statusCode" => 400
            ]);
            exit;
        }
        if ($chartType <= 0 || $locId <= 0) {
            echo json_encode([
                "error" => ["message" => "chartType and rateChartLocID are required"],
                "statusCode" => 400
            ]);
            exit;
        }

        $checkRes = sql_query("SELECT iFleet_BookingID, cDisposal, cReturnTrip
                               FROM fleet_booking
                               WHERE iFleet_BookingID = $iFleet_BookingID AND cStatus != 'X'
                               LIMIT 1");
        if (sql_num_rows($checkRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Booking not found"],
                "statusCode" => 404
            ]);
            exit;
        }
        $bookingRow = sql_fetch_assoc($checkRes);
        if (strtoupper(trim((string)($bookingRow['cDisposal'] ?? 'N'))) === 'Y') {
            echo json_encode([
                "error" => ["message" => "Disposal bookings do not use a rate chart location"],
                "statusCode" => 400
            ]);
            exit;
        }

        $locRes = sql_query("SELECT l.iRateChartLocID
                             FROM ft_ratechart_location l
                             INNER JOIN ft_ratechart_type t ON t.iVenChartType = l.iVenChartType AND t.cStatus = 'A'
                             WHERE l.iRateChartLocID = $locId
                             AND l.iVenChartType = $chartType
                             AND l.cStatus = 'A'
                             LIMIT 1");
        if (sql_num_rows($locRes) == 0) {
            echo json_encode([
                "error" => ["message" => "Location is not on this chart type"],
                "statusCode" => 400
            ]);
            exit;
        }

        $hasReturnTrip = array_key_exists('returnTrip', $_REQUEST) || array_key_exists('cReturnTrip', $_REQUEST);
        if ($hasReturnTrip) {
            $returnRaw = array_key_exists('returnTrip', $_REQUEST) ? $_REQUEST['returnTrip'] : $_REQUEST['cReturnTrip'];
            $returnFlag = strtoupper(trim((string)$returnRaw));
            $cReturnTrip = ($returnFlag === 'Y' || $returnFlag === 'YES' || $returnFlag === '1' || $returnFlag === 'TRUE') ? 'Y' : 'N';
        } else {
            $cReturnTrip = (strtoupper(trim((string)($bookingRow['cReturnTrip'] ?? 'N'))) === 'Y') ? 'Y' : 'N';
        }
        $returnSql = $hasReturnTrip ? ", cReturnTrip = '" . db_input($cReturnTrip) . "'" : '';

        $saveSql = "UPDATE fleet_booking
                    SET iVenChartType = $chartType, iRateChartLocID = $locId $returnSql
                    WHERE iFleet_BookingID = $iFleet_BookingID";
        if (!sql_query($saveSql)) {
            echo json_encode([
                "error" => ["message" => "Database error occurred while saving chart location"],
                "statusCode" => 500
            ]);
            exit;
        }

        echo json_encode([
            "data" => [
                "message" => "Chart type and location saved",
                "iFleet_BookingID" => $iFleet_BookingID,
                "chartType" => $chartType,
                "rateChartLocID" => $locId,
                "returnTrip" => $cReturnTrip
            ],
            "statusCode" => 200
        ]);
        break;

    // ===================== DEFAULT =====================
    default:
        echo json_encode([
            "error" => [
                "message" => "Invalid mode parameter"
            ],
            "statusCode" => 400
        ]);
        break;
}
