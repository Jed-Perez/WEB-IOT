<?php
declare(strict_types=1);

namespace App\Core;

use mysqli;

final class Database
{
    private static ?mysqli $connection = null;

    public static function connection(): mysqli
    {
        if (self::$connection !== null) {
            return self::$connection;
        }

        $config = self::settings();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        self::$connection = new mysqli(
            $config['hostname'],
            $config['username'],
            $config['password'],
            $config['database'],
            $config['port']
        );
        self::$connection->set_charset('utf8mb4');
        self::$connection->query("SET time_zone = '+00:00'");

        return self::$connection;
    }

    public static function settings(): array
    {
        return (new \Config\Database())->default;
    }

    public static function query(string $sql, array $parameters = []): \mysqli_stmt
    {
        $statement = self::connection()->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}
