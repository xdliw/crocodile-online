<?php
namespace Croc;

/**
 * Нереляционное хранилище активных комнат: история штрихов холста и чата.
 * Redis, если доступен; иначе запасной вариант — память процесса.
 */
class Store
{
    private ?\Redis $r = null;
    private array $mem = [];

    public function __construct()
    {
        if (class_exists('\Redis')) {
            try {
                $c = Config::get('redis');
                $r = new \Redis();
                if ($r->connect($c['host'], $c['port'], 1.0)) $this->r = $r;
            } catch (\Throwable $e) {
                error_log('Redis недоступен, использую память: ' . $e->getMessage());
            }
        }
    }

    public function usesRedis(): bool
    {
        return $this->r !== null;
    }

    public function push(string $key, string $val, int $max): void
    {
        if ($this->r) {
            try {
                $this->r->rPush($key, $val);
                $this->r->lTrim($key, -$max, -1);
                $this->r->expire($key, 6 * 3600);
                return;
            } catch (\Throwable $e) {
                $this->r = null;
            }
        }
        $this->mem[$key][] = $val;
        if (count($this->mem[$key]) > $max) {
            $this->mem[$key] = array_slice($this->mem[$key], -$max);
        }
    }

    public function all(string $key): array
    {
        if ($this->r) {
            try {
                return $this->r->lRange($key, 0, -1) ?: [];
            } catch (\Throwable $e) {
                $this->r = null;
            }
        }
        return $this->mem[$key] ?? [];
    }

    public function del(string $key): void
    {
        if ($this->r) {
            try { $this->r->del($key); } catch (\Throwable $e) { $this->r = null; }
        }
        unset($this->mem[$key]);
    }
}
