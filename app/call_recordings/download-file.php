<?php

require_once dirname(__DIR__, 2) . "/resources/require.php";
if (is_uuid($_GET['id'])) {

    $obj = new call_recordings;
    $obj->recording_uuid = $_GET['id'];
    $obj->binary = isset($_GET['binary']) ? true : false;
    $obj->skip_permission_check = true;
    $obj->public_download();

}
?>
