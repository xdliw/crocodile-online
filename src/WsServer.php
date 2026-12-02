<?php
namespace Croc;

/** Обработчик WebSocket-соединений: авторизация, лобби, делегирование в Room. */
class WsServer
{
    /** @var Room[] */
    private array $rooms = [];
    private array $sess = [];

    public function __construct()
    {
        Room::$store = new Store();
        error_log('Хранилище комнат: ' . (Room::$store->usesRedis() ? 'Redis' : 'память процесса (Redis не найден)'));
    }

    public function onConnect($c): void
    {
        $this->sess[$c->id] = ['ident' => null, 'room' => null, 'sec' => 0, 'n' => 0];
    }

    public function onClose($c): void
    {
        $this->detach($c, false);
        unset($this->sess[$c->id]);
    }

    private function out($c, array $m): void
    {
        $c->send(json_encode($m, JSON_UNESCAPED_UNICODE));
    }

    private function err($c, string $msg, ?string $code = null): void
    {
        $this->out($c, ['type' => 'error', 'message' => $msg, 'code' => $code]);
    }

    public function onMessage($c, $data): void
    {
        if (!isset($this->sess[$c->id]) || strlen($data) > 30000) return;
        $s = &$this->sess[$c->id];
        $now = time();
        if ($s['sec'] !== $now) { $s['sec'] = $now; $s['n'] = 0; }
        if (++$s['n'] > 150) return;                       // защита от флуда

        $m = json_decode($data, true);
        if (!is_array($m) || !isset($m['type'])) return;

        try {
            if ($m['type'] === 'auth') {
                $ident = Auth::identity((string) ($m['token'] ?? ''));
                if (!$ident) { $this->out($c, ['type' => 'auth_fail']); return; }
                $s['ident'] = $ident;
                $this->out($c, ['type' => 'authed', 'me' => $ident]);
                return;
            }
            if (!$s['ident']) { $this->out($c, ['type' => 'auth_fail']); return; }
            $this->dispatch($c, $s, $m);
        } catch (\Throwable $e) {
            error_log('WS error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->err($c, 'Внутренняя ошибка сервера');
        }
    }

    private function dispatch($c, array &$s, array $m): void
    {
        $id = $s['ident'];
        switch ($m['type']) {
            case 'list_rooms':
                $this->out($c, ['type' => 'rooms', 'rooms' => $this->listRooms()]);
                return;
            case 'create_room':
                $code = $this->newCode();
                $room = new Room($code, (bool) ($m['public'] ?? false), $id['id'], Words::defaultDeck());
                $this->rooms[$code] = $room;
                $this->join($c, $code);
                return;
            case 'join_room':
                $this->join($c, (string) ($m['code'] ?? ''));
                return;
            case 'quick_play':
                $this->quickPlay($c);
                return;
            case 'leave':
                $this->detach($c, true);
                return;
        }

        $room = $this->rooms[$s['room'] ?? ''] ?? null;
        $p = $room?->players[$id['id']] ?? null;
        if (!$room || !$p) return;
        $room->lastActive = time();
        $isOwner = $room->ownerId === $p->id;

        switch ($m['type']) {
            case 'chat':
                $room->chat($p, (string) ($m['text'] ?? ''));
                break;
            case 'draw':
                $room->draw($p, (array) ($m['ops'] ?? []));
                break;
            case 'clear':
                $room->clearCanvas($p);
                break;
            case 'pick':
                $room->pickWord($p, (int) ($m['i'] ?? 0));
                break;
            case 'start':
                if (!$isOwner) { $this->err($c, 'Начать игру может только владелец комнаты'); break; }
                if ($err = $room->start()) $this->err($c, $err);
                break;
            case 'settings':
                if (!$isOwner || !in_array($room->state, ['lobby', 'finished'], true)) break;
                $in = (array) ($m['settings'] ?? []);
                $deck = null;
                if (isset($in['setId']) && (int) $in['setId'] !== (int) $room->s['setId']) {
                    $deck = Words::visible((int) $in['setId'], $id['uid']);
                    if (!$deck) { $this->err($c, 'Этот набор слов недоступен'); break; }
                }
                $room->applySettings($in, $deck);
                $room->pushState();
                break;
            case 'kick':
                $t = $room->kick($p, (string) ($m['id'] ?? ''), (bool) ($m['ban'] ?? false));
                if ($t && $t->conn) {
                    $tc = $t->conn;
                    if (isset($this->sess[$tc->id])) $this->sess[$tc->id]['room'] = null;
                    $this->out($tc, ['type' => 'kicked', 'reason' => 'Владелец комнаты исключил вас']);
                }
                break;
        }
    }

    private function join($c, string $code): void
    {
        $s = &$this->sess[$c->id];
        $id = $s['ident'];
        $code = strtoupper(trim($code));
        $room = $this->rooms[$code] ?? null;
        if (!$room) { $this->err($c, 'Комната не найдена', 'no_room'); return; }
        if (in_array($id['id'], $room->banned, true)) { $this->err($c, 'Вы забанены в этой комнате'); return; }
        $existing = $room->players[$id['id']] ?? null;
        if (!$existing && count($room->players) >= $room->s['max']) { $this->err($c, 'Комната заполнена'); return; }

        if ($s['room'] && $s['room'] !== $code) $this->detach($c, true);

        if ($existing) {
            // возврат после обрыва связи или вход из второго окна
            if ($existing->conn && $existing->conn !== $c && $existing->connected) {
                $old = $existing->conn;
                if (isset($this->sess[$old->id])) $this->sess[$old->id]['room'] = null;
                $this->out($old, ['type' => 'kicked', 'reason' => 'Вы вошли из другого окна']);
            }
            $existing->conn = $c;
            $existing->connected = true;
            $existing->dcAt = null;
            $p = $existing;
        } else {
            $p = new Player($id['id'], $id['name'], $id['uid'], $id['guest']);
            $p->conn = $c;
            $room->players[$p->id] = $p;
            $room->sys($p->name . ' зашёл(а) в комнату');
        }
        $s['room'] = $code;
        $room->lastActive = time();
        $room->syncTo($p);
        $room->pushState();
    }

    private function quickPlay($c): void
    {
        $best = null;
        foreach ($this->rooms as $r) {
            if (!$r->public || count($r->players) >= $r->s['max']) continue;
            if (in_array($this->sess[$c->id]['ident']['id'], $r->banned, true)) continue;
            $score = ($r->state === 'lobby' ? 100 : 0) + count($r->players);
            if (!$best || $score > $best[0]) $best = [$score, $r];
        }
        if ($best) { $this->join($c, $best[1]->code); return; }
        $code = $this->newCode();
        $this->rooms[$code] = new Room($code, true, $this->sess[$c->id]['ident']['id'], Words::defaultDeck());
        $this->join($c, $code);
    }

    private function detach($c, bool $explicit): void
    {
        if (!isset($this->sess[$c->id])) return;
        $s = &$this->sess[$c->id];
        $code = $s['room'];
        $s['room'] = null;
        if (!$code || !isset($this->rooms[$code])) return;
        $room = $this->rooms[$code];
        $p = $room->players[$s['ident']['id']] ?? null;
        if (!$p || $p->conn !== $c) return;
        if ($explicit) $room->removePlayer($p->id);
        else $room->markDisconnected($p);
        if (!$room->players) {
            $room->destroy();
            unset($this->rooms[$code]);
        }
    }

    private function listRooms(): array
    {
        $out = [];
        foreach ($this->rooms as $r) {
            if (!$r->public || count($r->players) >= $r->s['max']) continue;
            $out[] = [
                'code' => $r->code, 'players' => count($r->players), 'max' => $r->s['max'],
                'state' => $r->state, 'deck' => $r->deck['name'], 'rounds' => $r->s['rounds'], 'time' => $r->s['time'],
            ];
        }
        usort($out, fn($a, $b) => $b['players'] <=> $a['players']);
        return array_slice($out, 0, 30);
    }

    private function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 5; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        } while (isset($this->rooms[$code]));
        return $code;
    }

    /** Раз в секунду: таймеры комнат и уборка пустых комнат. */
    public function tick(): void
    {
        $now = time();
        foreach ($this->rooms as $code => $r) {
            try {
                $r->tick();
            } catch (\Throwable $e) {
                error_log('tick ' . $code . ': ' . $e->getMessage());
            }
            if ($r->connectedCount() > 0) $r->lastActive = $now;
            if (!$r->players || $now - $r->lastActive > 60) {
                $r->destroy();
                unset($this->rooms[$code]);
            }
        }
    }
}
