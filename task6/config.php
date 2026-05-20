<?php
// config.php
$db_user = 'u82287';
$db_pass = '9387760';
$db_name = 'u82287';

// Режим отладки - выключен в production
define('DEBUG_MODE', false);

function getDB() {
    global $db_user, $db_pass, $db_name;
    static $db = null;
    if ($db === null) {
        try {
            $db = new PDO("mysql:host=localhost;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
                PDO::ATTR_PERSISTENT => true,
                PDO::ATTR_ERRMODE => DEBUG_MODE ? PDO::ERRMODE_EXCEPTION : PDO::ERRMODE_SILENT,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
        } catch (PDOException $e) {
            if (DEBUG_MODE) {
                die('Ошибка подключения к БД: ' . $e->getMessage());
            } else {
                error_log($e->getMessage());
                die('Технические работы. Пожалуйста, попробуйте позже.');
            }
        }
    }
    return $db;
}
?>
