<?php
namespace Croc;

/** Подписанные токены (HMAC-SHA256). Гость: t=g, пользователь: t=u. */
class Auth
{
    private const TTL = 30 * 86400;

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'));
    }

    private static function mac(string $body): string
    {
        return self::b64(hash_hmac('sha256', $body, Config::get('secret'), true));
    }

    public static function sign(array $payload): string
    {
        $payload['exp'] = time() + self::TTL;
        $body = self::b64(json_encode($payload, JSON_UNESCAPED_UNICODE));
        return $body . '.' . self::mac($body);
    }

    public static function verify(?string $token): ?array
    {
        if (!$token || substr_count($token, '.') !== 1) return null;
        [$body, $sig] = explode('.', $token);
        if (!hash_equals(self::mac($body), $sig)) return null;
        $p = json_decode(self::unb64($body), true);
        if (!is_array($p) || ($p['exp'] ?? 0) < time()) return null;
        return $p;
    }

    /** Возвращает личность игрока или null (токен плохой / пользователь заблокирован). */
    public static function identity(?string $token): ?array
    {
        $p = self::verify($token);
        if (!$p) return null;
        if (($p['t'] ?? '') === 'g') {
            return ['id' => 'g' . $p['gid'], 'uid' => null, 'name' => (string) $p['name'], 'role' => 'player', 'guest' => true];
        }
        $u = Db::q('SELECT id, display_name, role, is_banned FROM users WHERE id = ?', [(int) ($p['uid'] ?? 0)])->fetch();
        if (!$u || $u['is_banned']) return null;
        return ['id' => 'u' . $u['id'], 'uid' => (int) $u['id'], 'name' => $u['display_name'], 'role' => $u['role'], 'guest' => false];
    }
}
