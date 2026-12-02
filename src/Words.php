<?php
namespace Croc;

class Words
{
    public static function fallback(): array
    {
        return ['кот', 'дом', 'солнце', 'машина', 'дерево', 'самолёт', 'книга', 'гора', 'рыба', 'часы', 'зонт', 'мост'];
    }

    public static function pool(int $setId, int $n = 300): array
    {
        try {
            $rows = Db::q('SELECT word FROM words WHERE set_id = ? ORDER BY RAND() LIMIT ' . (int) $n, [$setId])
                ->fetchAll(\PDO::FETCH_COLUMN);
            return $rows ?: [];
        } catch (\Throwable $e) {
            error_log('Words::pool: ' . $e->getMessage());
            return [];
        }
    }

    public static function defaultDeck(): array
    {
        try {
            $d = Db::q("SELECT id, name, lang FROM word_sets WHERE owner_id IS NULL AND lang = 'ru' ORDER BY id LIMIT 1")->fetch();
            if ($d) return $d;
        } catch (\Throwable $e) {
            error_log('Words::defaultDeck: ' . $e->getMessage());
        }
        return ['id' => 0, 'name' => 'Стандартный', 'lang' => 'ru'];
    }

    /** Набор доступен пользователю: системный, публичный или его собственный. */
    public static function visible(int $setId, ?int $uid): ?array
    {
        $row = Db::q(
            'SELECT id, name, lang FROM word_sets WHERE id = ? AND (owner_id IS NULL OR is_public = 1 OR owner_id = ?)',
            [$setId, $uid ?? 0]
        )->fetch();
        return $row ?: null;
    }

    public static function clean($in): array
    {
        if (is_string($in)) $in = preg_split('/[\r\n,]+/u', $in);
        if (!is_array($in)) return [];
        $out = [];
        foreach ($in as $w) {
            $w = trim((string) preg_replace('/\s+/u', ' ', (string) $w));
            $len = mb_strlen($w);
            if ($len < 2 || $len > 40 || preg_match('/[<>\x00-\x1F]/u', $w)) continue;
            $out[mb_strtolower($w)] = $w;
        }
        return array_values(array_slice($out, 0, 2000));
    }
}
