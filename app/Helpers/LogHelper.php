<?php

namespace App\Helpers;

use App\Http\Controllers\Api\V1\LogsController;

class LogHelper
{
    public static function log($type, $voucher_id = null, $message = null)
    {
        $logController = new LogsController;

        return $logController->logAction($type, $voucher_id, $message);
    }

    public static function logUser($user_id, $user_name, $type, $voucher_id = null, $message = null)
    {
        $logController = new LogsController;

        return $logController->logActionUser($user_id, $user_name, $type, $voucher_id, $message);
    }
}
