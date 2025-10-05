<?php
/**
 * File: includes/Install/Deactivator.php
 * Namespace: RiseReserve\Install
 */

namespace RiseReserve\Install;

if ( ! defined('ABSPATH') ) exit;

class Deactivator {
    public static function deactivate(){
        // Данные НЕ удаляем. Здесь позже можно отписывать WP-Cron задачи и т.п.
    }
}