<?php
declare(strict_types=1);

function bdeDatabase(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $host = getenv('BDE_DB_HOST') ?: '127.0.0.1';
    $database = getenv('BDE_DB_NAME') ?: 'bde_app';
    $username = getenv('BDE_DB_USER') ?: 'root';
    $password = getenv('BDE_DB_PASSWORD');

    $connection = new PDO(
        "mysql:host={$host};dbname={$database};charset=utf8mb4",
        $username,
        $password === false ? '' : $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $connection;
}