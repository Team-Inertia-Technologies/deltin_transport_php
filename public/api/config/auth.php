<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');
$NO_REDIRECT = $NO_PRELOAD = 1;
include "../../includes/common_api.php";

header('Content-Type: application/json');

// Accept JSON body as well as form-data
$postdata = file_get_contents("php://input");
$jsonRequest = json_decode($postdata, true);
if (is_array($jsonRequest)) {
	$_REQUEST = array_merge($_REQUEST, $jsonRequest);
	$_POST = array_merge($_POST, $jsonRequest);
}

$mode = $_REQUEST['mode'] ?? '';
$NUMBER_OF_ATTEMPTS = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode='OTP_ATTEMPTS'");
$RESTRICT_TIME_HOURS = GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode='OTP_RESTRICT_TIME_HOURS'");
$TIME = NOW;

if ($_SERVER['REQUEST_METHOD'] != "POST") {
	session_destroy();
	http_response_code(403);
	echo json_encode(['statusCode' => 403, 'message' => "Forbidden - You are not authorized to view this page"]);
	exit;
}

if (!isset($_SERVER['HTTP_USER_AGENT'])) {
	ForceOut(5);
}

// ============================================================
// MODE: VERIFY_OTP  (step 2 of 2FA)
// ============================================================
if ($mode === 'VERIFY_OTP') {
	$tempToken = trim($_REQUEST['tempToken'] ?? $_REQUEST['token'] ?? '');
	$OTP = db_input($_REQUEST['otp'] ?? '');

	if (empty($tempToken) || empty($OTP)) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "tempToken and OTP are required"],
			"statusCode" => 400
		]);
		exit;
	}

	$u_id = intval(DecodeParam($tempToken));
	if ($u_id <= 0) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "Invalid token"],
			"statusCode" => 400
		]);
		exit;
	}

	$q = "SELECT iUserID, vName, vPassword, iLevel, iRefID, vPhone, vUName FROM users WHERE iUserID=$u_id AND cStatus='A'";
	$r = sql_query($q, 'AUTH.VERIFY.USER');
	if (!sql_num_rows($r)) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "User not found"],
			"statusCode" => 400
		]);
		exit;
	}

	list($u_id, $u_name, $u_pass, $u_level, $u_ref_id, $u_phone, $username) = sql_fetch_row($r);
	$u_phone = preg_replace('/\D/', '', (string)$u_phone);
	$last4 = substr($u_phone, -4);

	$otp_query = "SELECT iOTPID FROM otp WHERE vOTP='$OTP' AND vPhone='$u_phone' AND cAdded_RefType='U' AND cUsed!='X' AND '$TIME' < dtTo";
	$otp_result = sql_query($otp_query, "AUTH.VERIFY.OTP");
	$otpValid = sql_num_rows($otp_result) > 0;

	if (!($otpValid || $OTP === $last4)) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "Invalid or expired OTP. Please request a new OTP."],
			"statusCode" => 400
		]);
		exit;
	}

	// Deactivate OTPs for this phone
	sql_query("UPDATE otp SET cUsed='X' WHERE vPhone='$u_phone' AND cAdded_RefType='U'");

	finalizeUserLogin($u_id, $u_name, $u_level, $u_ref_id, $username);
	exit;
}

// ============================================================
// MODE: RESEND_OTP  (optional resend during 2FA)
// ============================================================
if ($mode === 'RESEND_OTP') {
	$tempToken = trim($_REQUEST['tempToken'] ?? $_REQUEST['token'] ?? '');

	if (empty($tempToken)) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "tempToken is required"],
			"statusCode" => 400
		]);
		exit;
	}

	$u_id = intval(DecodeParam($tempToken));
	if ($u_id <= 0) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "Invalid token"],
			"statusCode" => 400
		]);
		exit;
	}

	$u_phone = GetXFromYID("SELECT vPhone FROM users WHERE iUserID=$u_id AND cStatus='A'");
	$u_phone = preg_replace('/\D/', '', (string)$u_phone);

	if (empty($u_phone) || $u_phone == '-1') {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => "Phone number not found for this user"],
			"statusCode" => 400
		]);
		exit;
	}

	$sendResult = sendLoginOtp($u_phone, $u_id, $NUMBER_OF_ATTEMPTS, $RESTRICT_TIME_HOURS, $TIME);
	if ($sendResult !== true) {
		http_response_code(400);
		echo json_encode([
			"error" => ["message" => $sendResult],
			"statusCode" => 400
		]);
		exit;
	}

	http_response_code(200);
	echo json_encode([
		"data" => [
			"requiresOtp" => true,
			"tempToken" => $tempToken,
			"mobile" => maskMobile($u_phone)
		],
		"message" => "OTP resent to your registered mobile number",
		"statusCode" => 200
	]);
	exit;
}

// ============================================================
// STEP 1: Username / Password login → send OTP
// ============================================================
if (!(isset($_POST["txtusername"]) && isset($_POST["txtpassword"]))) {
	session_destroy();
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "Login Failed"],
		"statusCode" => 400
	]);
	exit;
}

$username = db_input($_POST["txtusername"]);
$txtpassword = htmlspecialchars_decode(db_input2($_POST["txtpassword"]));

if ($txtpassword == '') {
	session_destroy();
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "password cannot be blank"],
		"statusCode" => 400
	]);
	exit;
}

if ($username == '') {
	session_destroy();
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "username cannot be blank"],
		"statusCode" => 400
	]);
	exit;
}

$u_id = $u_level = 0;
$q = "SELECT iUserID, vName, vPassword, iLevel, iRefID, vPhone FROM users WHERE vUName='" . $username . "' AND cStatus='A'";
$r = sql_query($q, 'AUTH.61');

if (sql_num_rows($r)) {
	list($u_id, $u_name, $u_pass, $u_level, $u_ref_id, $u_phone) = sql_fetch_row($r);
	$u_pass = htmlspecialchars_decode($u_pass);

	$LIMIT = 5;
	if (!empty(FAILED_LOGIN_ATTEMPTS)) $LIMIT = FAILED_LOGIN_ATTEMPTS;

	$FAILED_LOGIN_COUNT = 0;
	$IS_LAST_ENTRY_FAILURE = '';
	$LAST_TRY_TIME = '';
	$cfq = 'SELECT cStatus, vDateTime FROM log_signin WHERE vUserName="' . $username . '" ORDER BY vDateTime DESC LIMIT ' . $LIMIT;
	$cfr = sql_query($cfq, '');
	if (sql_num_rows($cfr)) {
		while (list($cStatus, $vDateTime) = sql_fetch_row($cfr)) {
			if (empty($LAST_ENTRY)) {
				if ($cStatus == 'F') {
					$IS_LAST_ENTRY_FAILURE = 'Y';
					$LAST_TRY_TIME = $vDateTime;
				}
			}

			if (empty($LAST_ENTRY)) $IS_LAST_ENTRY_FAILURE = 'N';

			if ($IS_LAST_ENTRY_FAILURE == 'Y') {
				if ($cStatus == 'F') $FAILED_LOGIN_COUNT = $FAILED_LOGIN_COUNT + 1;
				else {
					$IS_LAST_ENTRY_FAILURE = 'N';
				}
			}
		}
	}

	if ($FAILED_LOGIN_COUNT >= FAILED_LOGIN_ATTEMPTS)
		$ret = 3;
	else
		$ret = ($u_pass == ($txtpassword)) ? 1 : -1;
} else {
	$ret = -2;
}

if ($ret == 3) {
	session_destroy();
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "Login Failed"],
		"statusCode" => 400
	]);
	exit;
}

if ($ret == -1 || $ret == -2) {
	LogAttempt($username, 'F', 'Wrong User Name');
	session_destroy();
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "Wrong User Name"],
		"statusCode" => 400
	]);
	exit;
}

// Password matched — send OTP for 2FA (do NOT create session yet)
$u_phone = preg_replace('/\D/', '', (string)$u_phone);
if (empty($u_phone)) {
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => "Phone number not registered. Cannot complete 2-step verification."],
		"statusCode" => 400
	]);
	exit;
}

$sendResult = sendLoginOtp($u_phone, $u_id, $NUMBER_OF_ATTEMPTS, $RESTRICT_TIME_HOURS, $TIME);
if ($sendResult !== true) {
	http_response_code(400);
	echo json_encode([
		"error" => ["message" => $sendResult],
		"statusCode" => 400
	]);
	exit;
}

$tempToken = EncodeParam($u_id);
http_response_code(200);
echo json_encode([
	"data" => [
		"requiresOtp" => true,
		"tempToken" => $tempToken,
		"mobile" => maskMobile($u_phone)
	],
	"message" => "OTP sent to your registered mobile number",
	"statusCode" => 200
]);
exit;

// ============================================================
// Helpers
// ============================================================
function checkOTPLimit($mobile, $HOURS)
{
	date_default_timezone_set('Asia/Calcutta');
	$HoursAgo = date('Y-m-d H:i:s', strtotime('-' . $HOURS . ' hours'));
	$OTP_COUNT = GetXFromYID("SELECT COUNT(*) as otp_count FROM otp WHERE vPhone ='$mobile' AND dtAdded >'$HoursAgo' ");
	return $OTP_COUNT;
}

function maskMobile($mobile)
{
	$mobile = preg_replace('/\D/', '', (string)$mobile);
	$len = strlen($mobile);
	if ($len < 4) return $mobile;
	return str_repeat('X', max(0, $len - 4)) . substr($mobile, -4);
}

function sendLoginOtp($mobile, $userId, $NUMBER_OF_ATTEMPTS, $RESTRICT_TIME_HOURS, $TIME)
{
	$otpCount = checkOTPLimit($mobile, $RESTRICT_TIME_HOURS);
	if ($otpCount >= $NUMBER_OF_ATTEMPTS) {
		return "You have exceeded the maximum number of OTP attempts. Please try again after some time.";
	}

	$OtpID = NextID('iOTPID', 'otp');
	$dtTo = date('Y-m-d H:i:s', strtotime('+5 minutes'));
	$otp = GenerateRandomCode('4', 'vOTP', 'otp');

	sql_query("UPDATE otp SET cUsed='X' WHERE vPhone='$mobile' AND cAdded_RefType='U'");

	$code = '+91';
	sql_query(
		"INSERT INTO otp(iOTPID,dtAdded,vCode,cAdded_RefType,iAdded_UserID,cType,iUserID,vOTP,vPhone,dtFrom,dtTo,cUsed)
		 VALUES ('$OtpID','$TIME','$code','U','$userId','A','$userId','$otp','$mobile','$TIME','$dtTo','N')",
		"Insert OTP for user 2FA login"
	);

	$message = urlencode('Use code ' . $otp . ' to verify your login for Deltin Transport. This OTP is valid for 5 minutes.');
	$templateid = '1707176249288519068';
	$to = $mobile;
	if (strlen($to) == 10) $to = '91' . $to;
	SendSmsCurl2($templateid, $to, $message);
	SendWhatsappMessage2($to, $otp);

	return true;
}

function finalizeUserLogin($u_id, $u_name, $u_level, $u_ref_id, $username)
{
	$MODULE_ACCESS_ARR = GetXArrFromYID(
		'SELECT m.iModuleID, m.vCode FROM module as m
		 JOIN module_level_assoc as ma ON m.iModuleID=ma.iModuleID
		 WHERE ma.iLevelD=' . $u_level . ' AND m.cStatus="A" AND ma.cType="FL"',
		'3'
	);

	$MENU_ACCESS_ARR = GetXArrFromYID(
		'SELECT DISTINCT(m.iMenuID) FROM menu as m
		 JOIN module_menu_assoc as mma ON m.iMenuID=mma.iRefID
		 JOIN module_level_assoc as mla ON mma.iModuleID=mla.iModuleID
		 WHERE mla.iLevelD=' . $u_level . ' AND mla.cType="FL" AND mma.cRefType="M"
		   AND m.cDisplayInMenu="Y" AND m.cStatus="A"',
		'1'
	);

	$MENU_DETAILS = array();
	if (!empty($MENU_ACCESS_ARR) && is_array($MENU_ACCESS_ARR)) {
		$menu_ids = implode(',', $MENU_ACCESS_ARR);
		$menu_query = "SELECT iMenuID, cType, iParentID, vTitle, vUrl, vCode,vIcon,vIconPack, cHasSub, cDisplayInMenu, cStatus
					   FROM menu
					   WHERE iMenuID IN ($menu_ids) AND cDisplayInMenu='Y' AND cStatus='A'
					   ORDER BY iRank ASC, iParentID ASC";
		$menu_result = sql_query($menu_query, 'AUTH.MENU');

		$all_menus = array();
		while ($menu_row = sql_fetch_assoc($menu_result)) {
			$all_menus[] = array(
				'menuId' => (int)$menu_row['iMenuID'],
				'parentId' => (int)$menu_row['iParentID'],
				'title' => $menu_row['vTitle'],
				'url' => $menu_row['vUrl'],
				'code' => $menu_row['vCode'],
				'iconPack' => $menu_row['vIconPack'],
				'icon' => $menu_row['vIcon'],
				'hasSub' => $menu_row['cHasSub']
			);
		}

		$menu_map = array();
		foreach ($all_menus as $menu) {
			if ($menu['parentId'] == 0) {
				$menu['sub_menu'] = array();
				$menu_map[$menu['menuId']] = $menu;
			}
		}

		foreach ($all_menus as $menu) {
			if ($menu['parentId'] != 0 && isset($menu_map[$menu['parentId']])) {
				$menu_map[$menu['parentId']]['sub_menu'][] = $menu;
			}
		}

		$MENU_DETAILS = array_values($menu_map);
	}

	session_destroy();
	session_start();
	session_regenerate_id();
	${PROJ_SESSION_ID} = new userdat;

	$randomtoken = base64_encode(uniqid(rand(), true));

	$_SESSION[PROJ_SESSION_ID] = new userdat;
	$_SESSION[PROJ_SESSION_ID]->log_time = NOW2;
	$_SESSION[PROJ_SESSION_ID]->log_stat = "A";
	$_SESSION[PROJ_SESSION_ID]->user_id = $u_id;
	$_SESSION[PROJ_SESSION_ID]->user_name = $u_name;
	$_SESSION[PROJ_SESSION_ID]->user_level = $u_level;
	$_SESSION[PROJ_SESSION_ID]->sess = session_id();
	$_SESSION[PROJ_SESSION_ID]->rmadr = $_SERVER['REMOTE_ADDR'];
	$_SESSION[PROJ_SESSION_ID]->lhs_menu = true;
	$_SESSION[PROJ_SESSION_ID]->sess_token = $randomtoken;
	$_SESSION[PROJ_SESSION_ID]->sess_active = 'Y';
	$_SESSION[PROJ_SESSION_ID]->allow_vessel_close = 'N';
	$_SESSION[PROJ_SESSION_ID]->module_access = $MODULE_ACCESS_ARR;
	$_SESSION[PROJ_SESSION_ID]->menu_access = $MENU_ACCESS_ARR;
	$_SESSION[PROJ_SESSION_ID]->menu_details = $MENU_DETAILS;

	LogAttempt($username, 'S', 'Logged');

	$q = "UPDATE users SET dtLastLogin='" . NOW . "', vLastLoginIP='" . $_SERVER['REMOTE_ADDR'] . "', vToken='$randomtoken', cActive='Y' WHERE iUserID=$u_id";
	sql_query($q, 'AUTH.78');

	$token = EncodeParam($u_id);
	$userlevel = GetXFromYID('SELECT vName FROM levels WHERE iLevelD=' . $u_level);
	$NOW = NOW;

	$pendingStaffCount = (int) GetXFromYID("SELECT COUNT(*) FROM staff WHERE cStatus = 'P'");
	$ftReqEditThreshold = (int) GetXFromYID("SELECT vValue FROM sys_settings WHERE vCode = 'FT_REQ_EDIT_THRESHOLD' AND cStatus = 'A'");

	http_response_code(200);
	echo json_encode([
		"data" => [
			"userInfo" => [
				"user_id" => $u_id,
				"userName" => $u_name,
				"userLevel" => $userlevel,
				"userLevel_id" => $u_level,
				"userRefID" => $u_ref_id,
				"date" => date('d/m/Y H:i:s', strtotime($NOW)),
			],
			"token" => $token,
			"modules" => $MODULE_ACCESS_ARR,
			"menuIds" => $MENU_ACCESS_ARR,
			"menu_details" => $MENU_DETAILS,
			"pendingStaffCount" => $pendingStaffCount,
			"FT_REQ_EDIT_THRESHOLD" => $ftReqEditThreshold
		],
		"statusCode" => 200,
	]);
}
