<?php
namespace Croc;

class Config
{
    private static ?array $c = null;

    public static function get(?string $key = null)
    {
        self::$c ??= require __DIR__ . '/../config.php';
        return $key === null ? self::$c : self::$c[$key];
    }
}
