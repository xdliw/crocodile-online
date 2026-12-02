<?php
namespace Croc;

use PDO;
use PDOException;
use PDOStatement;

class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = Config::get('db');
            self::$pdo = new PDO($c['dsn'], $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return self::$pdo;
    }

    /** Выполняет запрос; при потере соединения (MySQL gone away) переподключается один раз. */
    public static function q(string $sql, array $args = []): PDOStatement
    {
        for ($try = 0;; $try++) {
            try {
                $st = self::pdo()->prepare($sql);
                $st->execute($args);
                return $st;
            } catch (PDOException $e) {
                $code = $e->errorInfo[1] ?? 0;
                if ($try === 0 && in_array($code, [2006, 2013], true)) {
                    self::$pdo = null;
                    continue;
                }
                throw $e;
            }
        }
    }
}
