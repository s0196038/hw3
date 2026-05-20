<?php
// config.php - единая точка подключения к БД
$db_user = 'u82287';
$db_pass = '9387760';
$db_name = 'u82287';

function getDB() {
    global $db_user, $db_pass, $db_name;
    static $db = null;
    if ($db === null) {
        try {
            $db = new PDO("mysql:host=localhost;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass, [
                PDO::ATTR_PERSISTENT => true,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
        } catch (PDOException $e) {
            die('Ошибка подключения к БД: ' . $e->getMessage());
        }
    }
    return $db;
}
?>