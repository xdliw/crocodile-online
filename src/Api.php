<?php
namespace Croc;

use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

/** HTTP: статика из public/ и JSON API (/api/...). */
class Api
{
    private const MIME = [
        'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8', 'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'ico' => 'image/x-icon',
        'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8',
    ];

    public static function handle(Request $req): Response
    {
        $path = rawurldecode($req->path());
        if (strncmp($path, '/api/', 5) === 0) return self::api($req, substr($path, 5));
        return self::staticFile($path);
    }

    private static function json($data, int $status = 200): Response
    {
        return new Response($status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private static function staticFile(string $path): Response
    {
        $root = realpath(__DIR__ . '/../public');
        if ($path === '/' || $path === '') $path = '/index.html';
        $file = realpath($root . $path);
        if (!$file || strncmp($file, $root . DIRECTORY_SEPARATOR, strlen($root) + 1) !== 0 || !is_file($file)) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], '404 Not Found');
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        return new Response(200, [
            'Content-Type' => self::MIME[$ext] ?? 'application/octet-stream',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], file_get_contents($file));
    }

    private static function api(Request $req, string $path): Response
    {
        try {
            return self::json(self::route($req, trim($path, '/')) ?? ['ok' => true]);
        } catch (ApiError $e) {
            return self::json(['error' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            error_log('API: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return self::json(['error' => 'Ошибка сервера'], 500);
        }
    }

    // ---------- вспомогательное ----------

    private static function ident(Request $req, bool $required = true): ?array
    {
        $h = (string) $req->header('authorization', '');
        $token = strncasecmp($h, 'Bearer ', 7) === 0 ? substr($h, 7) : null;
        $id = Auth::identity($token);
        if (!$id && $required) throw new ApiError('Требуется вход', 401);
        return $id;
    }

    private static function user(Request $req): array
    {
        $id = self::ident($req);
        if ($id['guest']) throw new ApiError('Доступно только зарегистрированным пользователям', 403);
        return $id;
    }

    private static function admin(Request $req): array
    {
        $id = self::user($req);
        if ($id['role'] !== 'admin') throw new ApiError('Только для администратора', 403);
        return $id;
    }

    private static function cleanName(string $n): string
    {
        $n = trim((string) preg_replace('/[\x00-\x1F<>]/u', '', $n));
        $n = mb_substr($n, 0, 20);
        if (mb_strlen($n) < 2) throw new ApiError('Имя: от 2 до 20 символов');
        return $n;
    }

    private static function session(int $uid): array
    {
        $u = Db::q('SELECT id, username, display_name, role FROM users WHERE id = ?', [$uid])->fetch();
        return [
            'token' => Auth::sign(['t' => 'u', 'uid' => $uid]),
            'user' => ['id' => 'u' . $u['id'], 'name' => $u['display_name'], 'username' => $u['username'], 'role' => $u['role'], 'guest' => false],
        ];
    }

    // ---------- маршруты ----------

    private static function route(Request $req, string $path)
    {
        $method = $req->method();
        $b = $method === 'GET' ? [] : (json_decode($req->rawBody(), true) ?: []);
        $parts = explode('/', $path);

        switch ($parts[0]) {
            case 'config':
                return ['ws_port' => Config::get('ws_port')];

            case 'guest':
                $name = self::cleanName((string) ($b['name'] ?? ''));
                $gid = bin2hex(random_bytes(5));
                return [
                    'token' => Auth::sign(['t' => 'g', 'gid' => $gid, 'name' => $name]),
                    'user' => ['id' => 'g' . $gid, 'name' => $name, 'role' => 'player', 'guest' => true],
                ];

            case 'register':
                $login = trim((string) ($b['username'] ?? ''));
                $pass = (string) ($b['password'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $login)) throw new ApiError('Логин: 3–20 символов, латиница, цифры и _');
                if (strlen($pass) < 6 || strlen($pass) > 72) throw new ApiError('Пароль: от 6 до 72 символов');
                $name = self::cleanName((string) ($b['name'] ?? '') ?: $login);
                try {
                    Db::q('INSERT INTO users (username, password_hash, display_name) VALUES (?,?,?)',
                        [$login, password_hash($pass, PASSWORD_DEFAULT), $name]);
                } catch (\PDOException $e) {
                    if (($e->errorInfo[1] ?? 0) === 1062) throw new ApiError('Такой логин уже занят', 409);
                    throw $e;
                }
                return self::session((int) Db::pdo()->lastInsertId());

            case 'login':
                $u = Db::q('SELECT id, password_hash, is_banned FROM users WHERE username = ?', [trim((string) ($b['username'] ?? ''))])->fetch();
                if (!$u || !password_verify((string) ($b['password'] ?? ''), $u['password_hash'])) throw new ApiError('Неверный логин или пароль', 401);
                if ($u['is_banned']) throw new ApiError('Аккаунт заблокирован', 403);
                return self::session((int) $u['id']);

            case 'me':
                $id = self::ident($req);
                if ($id['guest']) return ['user' => $id];
                $u = Db::q('SELECT username, display_name, role, games_played, games_won, total_score, created_at FROM users WHERE id = ?', [$id['uid']])->fetch();
                $recent = Db::q('SELECT room_code, score, place, players, played_at FROM game_results WHERE user_id = ? ORDER BY id DESC LIMIT 10', [$id['uid']])->fetchAll();
                return ['user' => $id, 'stats' => $u, 'recent' => $recent];

            case 'wordsets':
                return self::wordsets($req, $method, $parts, $b);

            case 'admin':
                return self::adminRoutes($req, $method, $parts, $b);
        }
        throw new ApiError('Не найдено', 404);
    }

    private static function wordsets(Request $req, string $method, array $parts, array $b)
    {
        $id = self::ident($req);
        $uid = $id['uid'] ?? 0;
        $isAdmin = $id['role'] === 'admin';
        $setId = isset($parts[1]) ? (int) $parts[1] : 0;

        if ($method === 'GET' && !$setId) {
            $where = $isAdmin ? '1=1' : '(s.owner_id IS NULL OR s.owner_id = ? OR s.is_public = 1)';
            $rows = Db::q("SELECT s.id, s.name, s.lang, s.owner_id, s.is_public, (SELECT COUNT(*) FROM words w WHERE w.set_id = s.id) AS cnt
                           FROM word_sets s WHERE $where ORDER BY s.owner_id IS NOT NULL, s.id", $isAdmin ? [] : [$uid])->fetchAll();
            return ['sets' => array_map(fn($r) => [
                'id' => (int) $r['id'], 'name' => $r['name'], 'lang' => $r['lang'], 'count' => (int) $r['cnt'],
                'system' => $r['owner_id'] === null, 'mine' => $r['owner_id'] !== null && (int) $r['owner_id'] === $uid,
                'public' => (bool) $r['is_public'],
                'canEdit' => $isAdmin || ($r['owner_id'] !== null && (int) $r['owner_id'] === $uid),
            ], $rows)];
        }

        if ($method === 'GET') {
            $s = Db::q('SELECT id, name, lang, owner_id, is_public FROM word_sets WHERE id = ?', [$setId])->fetch();
            if (!$s || !($isAdmin || $s['owner_id'] === null || $s['is_public'] || (int) $s['owner_id'] === $uid)) throw new ApiError('Набор не найден', 404);
            $words = Db::q('SELECT word FROM words WHERE set_id = ? ORDER BY word', [$setId])->fetchAll(\PDO::FETCH_COLUMN);
            return ['set' => ['id' => (int) $s['id'], 'name' => $s['name'], 'lang' => $s['lang'], 'public' => (bool) $s['is_public'], 'system' => $s['owner_id'] === null], 'words' => $words];
        }

        $id = self::user($req);
        if ($method === 'POST' && !$setId) {
            [$name, $lang, $words] = self::deckInput($b);
            $system = $isAdmin && !empty($b['system']);
            if (!$system && (int) Db::q('SELECT COUNT(*) FROM word_sets WHERE owner_id = ?', [$uid])->fetchColumn() >= 20) {
                throw new ApiError('Не больше 20 своих наборов слов');
            }
            Db::q('INSERT INTO word_sets (name, lang, owner_id, is_public) VALUES (?,?,?,?)',
                [$name, $lang, $system ? null : $uid, !empty($b['public']) ? 1 : 0]);
            $newId = (int) Db::pdo()->lastInsertId();
            self::saveWords($newId, $words);
            return ['id' => $newId];
        }

        $s = Db::q('SELECT id, owner_id FROM word_sets WHERE id = ?', [$setId])->fetch();
        if (!$s) throw new ApiError('Набор не найден', 404);
        if (!($isAdmin || (int) $s['owner_id'] === $uid)) throw new ApiError('Нет прав на этот набор', 403);

        if ($method === 'PUT') {
            [$name, $lang, $words] = self::deckInput($b);
            Db::q('UPDATE word_sets SET name = ?, lang = ?, is_public = ? WHERE id = ?', [$name, $lang, !empty($b['public']) ? 1 : 0, $setId]);
            self::saveWords($setId, $words, true);
            return ['ok' => true];
        }
        if ($method === 'DELETE') {
            Db::q('DELETE FROM word_sets WHERE id = ?', [$setId]);
            return ['ok' => true];
        }
        throw new ApiError('Метод не поддерживается', 405);
    }

    private static function deckInput(array $b): array
    {
        $name = trim((string) preg_replace('/[\x00-\x1F<>]/u', '', (string) ($b['name'] ?? '')));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) throw new ApiError('Название: от 2 до 40 символов');
        $lang = in_array($b['lang'] ?? 'ru', ['ru', 'en'], true) ? $b['lang'] : 'ru';
        $words = Words::clean($b['words'] ?? []);
        if (count($words) < 5) throw new ApiError('Нужно минимум 5 слов (по одному в строке, от 2 до 40 символов)');
        return [$name, $lang, $words];
    }

    private static function saveWords(int $setId, array $words, bool $replace = false): void
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if ($replace) Db::q('DELETE FROM words WHERE set_id = ?', [$setId]);
            $st = $pdo->prepare('INSERT IGNORE INTO words (set_id, word) VALUES (?, ?)');
            foreach ($words as $w) $st->execute([$setId, $w]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function adminRoutes(Request $req, string $method, array $parts, array $b)
    {
        $me = self::admin($req);
        if ($parts[1] === 'users' && $method === 'GET' && !isset($parts[2])) {
            $q = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) ($req->get('q') ?? ''))) . '%';
            $rows = Db::q('SELECT id, username, display_name, role, is_banned, games_played, created_at FROM users
                           WHERE username LIKE ? OR display_name LIKE ? ORDER BY id DESC LIMIT 100', [$q, $q])->fetchAll();
            return ['users' => $rows];
        }
        if ($parts[1] === 'users' && ($parts[3] ?? '') === 'ban' && $method === 'POST') {
            $uid = (int) $parts[2];
            if ($uid === $me['uid']) throw new ApiError('Нельзя заблокировать себя');
            Db::q('UPDATE users SET is_banned = ? WHERE id = ?', [!empty($b['banned']) ? 1 : 0, $uid]);
            return ['ok' => true];
        }
        throw new ApiError('Не найдено', 404);
    }
}
