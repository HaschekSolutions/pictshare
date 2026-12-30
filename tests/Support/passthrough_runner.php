<?php
/**
 * Runs one passthrough request in its own process, because a successful request
 * ends in exit() and UPLOAD_CODE/ALLOWED_SUBNET are constants.
 * Usage: php passthrough_runner.php '<json: constants, request, fixture, url>'
 * Response body goes to STDOUT, the HTTP status code to STDERR.
 */
$job = json_decode($argv[1], true);
foreach ($job['constants'] as $name => $value)
    define($name, $value);

require __DIR__ . '/../bootstrap.php';

$_REQUEST = $job['request'];
$upload = tempnam(sys_get_temp_dir(), 'ptupload');
copy(__DIR__ . '/../fixtures/' . $job['fixture'], $upload);
$_FILES['file'] = ['tmp_name' => $upload, 'name' => $job['fixture'], 'error' => UPLOAD_ERR_OK, 'size' => filesize($upload)];

// PHP removes the upload itself after a real request
register_shutdown_function(function () use ($upload) {
    @unlink($upload);
    fwrite(STDERR, 'status=' . (http_response_code() ?: 200));
});

if (isset($job['memory_limit']))
    ini_set('memory_limit', $job['memory_limit']);

echo json_encode((new API($job['url']))->act());
