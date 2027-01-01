<?php

require_once dirname(__DIR__, 2).'/resources/require.php';
require_once 'resources/check_auth.php';

$binary = isset($_GET['binary']);
$permission = $binary ? 'call_recording_download' : 'call_recording_play';
if (empty($_SESSION['authorized']) || !permission_exists($permission)
	|| !hash_equals((string) ($_SESSION['user_hash'] ?? ''), hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''))) {
	http_response_code(403);
	exit;
}

$id = $_GET['id'] ?? null;
$domainUuid = $_SESSION['domain_uuid'] ?? null;
if (!is_uuid($id) || !is_uuid($domainUuid)) {
	http_response_code(404);
	exit;
}

$database = new database();
$recording = $database->select(
	'select call_recording_uuid from view_call_recordings where call_recording_uuid = :id and domain_uuid = :domain_uuid',
	['id' => $id, 'domain_uuid' => $domainUuid],
	'row'
);
if (empty($recording['call_recording_uuid'])) {
	http_response_code(404);
	exit;
}

$download = new call_recordings();
$download->recording_uuid = $id;
$download->binary = $binary;
$download->download();
