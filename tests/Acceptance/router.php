<?php

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

if (PHP_SAPI !== 'cli-server' || ! getenv('F5_SECRET') || ! hash_equals(getenv('F5_SECRET'), $_SERVER['HTTP_X_F5'] ?? '') || ! str_starts_with($_SERVER['REQUEST_URI'], '/api/v1/client/')) {
    http_response_code(404);
    exit;
}
require __DIR__.'/common.php';
$app = bootAcceptance(getenv('F5_SCENARIO'));
Carbon::setTestNow(Carbon::createFromTimestampUTC((int) file_get_contents(workspace().'/clock')));
$app->handleRequest(Request::capture());

return true;
