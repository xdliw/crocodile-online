<?php
namespace Croc;

/** Игровая комната: состояние, раунды, очки, чат, холст. Живёт в памяти WS-процесса. */
class Room
{
    public static Store $store;

    /** @var Player[] */
    public array $players = [];
    public array $banned = [];
    public array $s;                       // настройки: rounds, time, max, setId
    public array $deck = ['id' => 0, 'name' => 'Стандартный', 'lang' => 'ru'];
    public string $state = 'lobby';        // lobby | choosing | drawing | turnEnd | finished
    public int $round = 0;
    public array $queue = [];
    public ?string $drawerId = null;
    public ?string $lastDrawerId = null;   // кто рисовал предыдущий ход (чтобы не рисовать два хода подряд)
    public ?string $word = null;
    public array $options = [];
    public array $mask = [];
    public array $hintAt = [];
    public int $endsAt = 0;
    public int $total = 0;
    public array $pool = [];
    public int $lastActive;

    private const CHOOSE_SECONDS = 15;
    private const TURN_END_SECONDS = 6;
    private const RECONNECT_GRACE = 45;

    public function __construct(public string $code, public bool $public, public string $ownerId, array $deck)
    {
        $this->deck = $deck;
        $this->s = ['rounds' => 3, 'time' => 100, 'max' => 10, 'hints' => 2, 'setId' => (int) $deck['id']];
        $this->lastActive = time();
    }

    private function key(string $k): string
    {
        return "croc:room:{$this->code}:$k";
    }

    // ---------- отправка ----------

    public function send(Player $p, array $m): void
    {
        if ($p->conn && $p->connected) {
            $p->conn->send(json_encode($m, JSON_UNESCAPED_UNICODE));
        }
    }

    public function broadcast(array $m, ?string $except = null): void
    {
        $json = json_encode($m, JSON_UNESCAPED_UNICODE);
        foreach ($this->players as $p) {
            if ($p->id !== $except && $p->conn && $p->connected) $p->conn->send($json);
        }
    }

    public function say(string $kind, string $name, string $text, bool $persist = true): void
    {
        $m = ['type' => 'chat', 'kind' => $kind, 'name' => $name, 'text' => $text];
        if ($persist) self::$store->push($this->key('chat'), json_encode($m, JSON_UNESCAPED_UNICODE), 60);
        $this->broadcast($m);
    }

    public function sys(string $text, string $kind = 'sys'): void
    {
        $this->say($kind, '', $text);
    }

    public function snapshot(Player $v): array
    {
        $reveal = $this->word !== null && (
            $this->state === 'turnEnd'
            || ($this->state === 'drawing' && ($v->id === $this->drawerId || $v->guessed))
        );
        $pl = [];
        foreach ($this->players as $q) {
            $pl[] = [
                'id' => $q->id, 'name' => $q->name, 'score' => $q->score, 'gain' => $q->gain,
                'connected' => $q->connected, 'guessed' => $q->guessed, 'guest' => $q->guest,
                'drawer' => $q->id === $this->drawerId, 'owner' => $q->id === $this->ownerId,
            ];
        }
        $left = in_array($this->state, ['choosing', 'drawing', 'turnEnd'], true) ? max(0, $this->endsAt - time()) : 0;
        return [
            'type' => 'room', 'code' => $this->code, 'public' => $this->public, 'me' => $v->id,
            'owner' => $this->ownerId, 'settings' => $this->s, 'deck' => $this->deck['name'],
            'state' => $this->state, 'round' => $this->round, 'drawer' => $this->drawerId,
            'mask' => $this->mask, 'word' => $reveal ? $this->word : null,
            'left' => $left, 'total' => $this->total, 'players' => $pl,
        ];
    }

    public function pushState(): void
    {
        foreach ($this->players as $p) $this->send($p, $this->snapshot($p));
    }

    /** Состояние + история холста и чата для вошедшего (или вернувшегося) игрока. */
    public function syncTo(Player $p): void
    {
        $this->send($p, $this->snapshot($p));
        $ops = [];
        foreach (self::$store->all($this->key('ops')) as $batch) {
            foreach (json_decode($batch, true) ?: [] as $o) $ops[] = $o;
        }
        $chat = array_map(fn($s) => json_decode($s, true), self::$store->all($this->key('chat')));
        $this->send($p, ['type' => 'sync', 'ops' => $ops, 'chat' => $chat]);
        if ($p->id === $this->drawerId && $this->state === 'choosing') {
            $this->send($p, ['type' => 'choose', 'options' => $this->options]);
        }
    }

    public function destroy(): void
    {
        self::$store->del($this->key('ops'));
        self::$store->del($this->key('chat'));
    }

    public function connectedCount(): int
    {
        return count(array_filter($this->players, fn($p) => $p->connected));
    }

    // ---------- настройки и модерация ----------

    public function applySettings(array $in, ?array $deck): void
    {
        $this->s['rounds'] = max(1, min(10, (int) ($in['rounds'] ?? $this->s['rounds'])));
        $this->s['time'] = max(10, min(900, (int) ($in['time'] ?? $this->s['time'])));
        $this->s['max'] = max(count($this->players), 2, min(15, (int) ($in['max'] ?? $this->s['max'])));
        $this->s['hints'] = max(0, min(5, (int) ($in['hints'] ?? $this->s['hints'])));
        if (isset($in['public'])) $this->public = (bool) $in['public'];
        if ($deck) {
            $this->deck = $deck;
            $this->s['setId'] = (int) $deck['id'];
            $this->pool = [];
        }
    }

    /** Исключает игрока (владелец комнаты). Возвращает удалённого игрока. */
    public function kick(Player $by, string $targetId, bool $ban): ?Player
    {
        if ($by->id !== $this->ownerId || $targetId === $by->id || !isset($this->players[$targetId])) return null;
        $t = $this->players[$targetId];
        if ($ban) $this->banned[] = $targetId;
        $this->sys($t->name . ($ban ? ' забанен(а) в этой комнате' : ' исключён(а) из комнаты'));
        $this->removePlayer($targetId, true);
        return $t;
    }

    // ---------- ход игры ----------

    public function start(): ?string
    {
        if (!in_array($this->state, ['lobby', 'finished'], true)) return 'Игра уже идёт';
        foreach ($this->players as $id => $p) if (!$p->connected) unset($this->players[$id]);
        if (count($this->players) < 2) return 'Нужно минимум 2 игрока';
        foreach ($this->players as $p) { $p->score = 0; $p->gain = 0; $p->guessed = false; }
        $this->round = 0;
        $this->pool = [];
        $this->drawerId = null;
        $this->lastDrawerId = null;
        $this->word = null;
        $this->sys('Игра началась! Раундов: ' . $this->s['rounds']);
        $this->startRound();
        return null;
    }

    private function startRound(): void
    {
        $this->round++;
        $ids = array_keys($this->players);
        shuffle($ids);                       // порядок ведущих в раунде — случайный, каждый рисует по разу
        // тот, кто рисовал последним в прошлом раунде, не должен рисовать первым в новом (иначе два хода подряд)
        if (count($ids) > 1 && $ids[0] === $this->lastDrawerId) {
            $j = random_int(1, count($ids) - 1);
            [$ids[0], $ids[$j]] = [$ids[$j], $ids[0]];
        }
        $this->queue = $ids;
        $this->nextTurn();
    }

    private function nextTurn(): void
    {
        if ($this->connectedCount() < 2) {
            $this->abort('Игроков осталось слишком мало — игра остановлена');
            return;
        }
        while ($this->queue) {
            $id = array_shift($this->queue);
            if (isset($this->players[$id]) && $this->players[$id]->connected) {
                $this->beginChoose($id);
                return;
            }
        }
        if ($this->round >= $this->s['rounds']) {
            $this->finish();
            return;
        }
        $this->startRound();
    }

    private function abort(string $why): void
    {
        $this->state = 'lobby';
        $this->drawerId = null;
        $this->word = null;
        $this->mask = [];
        self::$store->del($this->key('ops'));
        $this->broadcast(['type' => 'clear']);
        $this->sys($why);
        $this->pushState();
    }

    private function takeWords(int $n): array
    {
        $out = [];
        for ($try = 0; $try < 3 && count($out) < $n; $try++) {
            if (count($this->pool) < $n) {
                $new = Words::pool($this->s['setId']) ?: Words::fallback();
                shuffle($new);
                $this->pool = array_merge($this->pool, $new);
            }
            while (count($out) < $n && $this->pool) {
                $w = array_pop($this->pool);
                if (!in_array($w, $out, true)) $out[] = $w;
            }
        }
        return $out;
    }

    private function beginChoose(string $id): void
    {
        $this->drawerId = $id;
        $this->lastDrawerId = $id;
        $this->state = 'choosing';
        $this->options = $this->takeWords(3);
        $this->word = null;
        $this->mask = [];
        $this->hintAt = [];
        foreach ($this->players as $p) { $p->guessed = false; $p->gain = 0; }
        self::$store->del($this->key('ops'));
        $this->broadcast(['type' => 'clear']);
        $this->total = self::CHOOSE_SECONDS;
        $this->endsAt = time() + $this->total;
        $this->pushState();
        $this->send($this->players[$id], ['type' => 'choose', 'options' => $this->options]);
    }

    public function pickWord(Player $p, int $i): void
    {
        if ($this->state !== 'choosing' || $p->id !== $this->drawerId) return;
        $this->chooseWord($this->options[$i] ?? $this->options[0]);
    }

    private function chooseWord(string $w): void
    {
        $this->word = $w;
        $this->state = 'drawing';
        $this->total = $this->s['time'];
        $this->endsAt = time() + $this->total;
        $this->mask = [];
        $letters = 0;
        foreach (mb_str_split($w) as $ch) {
            if (preg_match('/[\p{L}\p{N}]/u', $ch)) { $this->mask[] = '_'; $letters++; }
            else $this->mask[] = $ch;
        }
        // подсказки: число задано в настройках (0–5), но открыто не больше половины букв слова;
        // открываются равномерно: при n буквах — после k/(n+1) времени раунда, k = 1..n
        $n = min((int) $this->s['hints'], intdiv($letters, 2));
        $this->hintAt = [];
        for ($k = 1; $k <= $n; $k++) $this->hintAt[] = time() + (int) round($this->total * $k / ($n + 1));
        $this->pushState();
    }

    private function revealHint(): void
    {
        $hidden = [];
        foreach ($this->mask as $i => $c) if ($c === '_') $hidden[] = $i;
        if (count($hidden) <= 1) return;
        $i = $hidden[array_rand($hidden)];
        $this->mask[$i] = mb_str_split($this->word)[$i];
        $this->broadcast(['type' => 'mask', 'mask' => $this->mask]);
    }

    public function endTurn(): void
    {
        if (!in_array($this->state, ['choosing', 'drawing'], true)) return;
        $word = $this->word;
        $this->state = 'turnEnd';
        $this->total = self::TURN_END_SECONDS;
        $this->endsAt = time() + $this->total;
        if ($word !== null) $this->sys('Слово было: ' . $word);
        $this->pushState();
    }

    private function finish(): void
    {
        $this->state = 'finished';
        $this->drawerId = null;
        $this->word = null;
        $rank = array_values($this->players);
        usort($rank, fn($a, $b) => $b->score <=> $a->score);
        $res = [];
        $place = 0;
        $prev = null;
        foreach ($rank as $i => $p) {
            if ($prev === null || $p->score !== $prev) { $place = $i + 1; $prev = $p->score; }
            $res[] = ['id' => $p->id, 'score' => $p->score, 'place' => $place];
        }
        $this->saveResults($res);
        $this->sys('Игра окончена!');
        $this->pushState();
    }

    private function saveResults(array $res): void
    {
        try {
            $n = count($res);
            foreach ($res as $r) {
                $p = $this->players[$r['id']];
                Db::q('INSERT INTO game_results (room_code, user_id, nickname, score, place, players) VALUES (?,?,?,?,?,?)',
                    [$this->code, $p->uid, $p->name, $r['score'], $r['place'], $n]);
                if ($p->uid) {
                    Db::q('UPDATE users SET games_played = games_played + 1, total_score = total_score + ?, games_won = games_won + ? WHERE id = ?',
                        [max(0, $r['score']), ($r['place'] === 1 && $r['score'] > 0) ? 1 : 0, $p->uid]);
                }
            }
        } catch (\Throwable $e) {
            error_log('saveResults: ' . $e->getMessage());
        }
    }

    /** Вызывается раз в секунду. */
    public function tick(): void
    {
        $now = time();
        foreach ($this->players as $id => $p) {
            if (!$p->connected && $p->dcAt !== null && $now - $p->dcAt > self::RECONNECT_GRACE) {
                $this->removePlayer($id);
            }
        }
        if ($this->state === 'choosing') {
            if ($now >= $this->endsAt) $this->chooseWord($this->options[array_rand($this->options)]);
            else $this->broadcast(['type' => 'tick', 'left' => $this->endsAt - $now]);
        } elseif ($this->state === 'drawing') {
            while ($this->hintAt && $now >= $this->hintAt[0]) {
                array_shift($this->hintAt);
                $this->revealHint();
            }
            $left = $this->endsAt - $now;
            if ($left <= 0) $this->endTurn();
            else $this->broadcast(['type' => 'tick', 'left' => $left]);
        } elseif ($this->state === 'turnEnd') {
            if ($now >= $this->endsAt) $this->nextTurn();
            else $this->broadcast(['type' => 'tick', 'left' => $this->endsAt - $now]);
        }
    }

    // ---------- игроки ----------

    public function removePlayer(string $id, bool $silent = false): void
    {
        $p = $this->players[$id] ?? null;
        if (!$p) return;
        $wasDrawer = $id === $this->drawerId;
        unset($this->players[$id]);
        if (!$this->players) return;
        if ($id === $this->ownerId) {
            foreach ($this->players as $q) if ($q->connected) { $this->ownerId = $q->id; break; }
            if (!isset($this->players[$this->ownerId])) $this->ownerId = array_key_first($this->players);
            $this->sys($this->players[$this->ownerId]->name . ' теперь владелец комнаты');
        }
        if (!$silent) $this->sys($p->name . ' вышел(а)');
        if ($wasDrawer && in_array($this->state, ['choosing', 'drawing'], true)) $this->endTurn();
        else $this->checkAllGuessed();
        $this->pushState();
    }

    public function markDisconnected(Player $p): void
    {
        if (in_array($this->state, ['lobby', 'finished'], true)) {
            $this->removePlayer($p->id);
            return;
        }
        $p->connected = false;
        $p->conn = null;
        $p->dcAt = time();
        $this->sys($p->name . ' потерял(а) соединение');
        if ($p->id === $this->drawerId && in_array($this->state, ['choosing', 'drawing'], true)) $this->endTurn();
        else $this->checkAllGuessed();
        $this->pushState();
    }

    private function checkAllGuessed(): void
    {
        if ($this->state !== 'drawing') return;
        $guessers = array_filter($this->players, fn($p) => $p->connected && $p->id !== $this->drawerId);
        if ($guessers && !array_filter($guessers, fn($p) => !$p->guessed)) $this->endTurn();
    }

    // ---------- чат и угадывание ----------

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = str_replace('ё', 'е', $s);
        $s = preg_replace('/[-_]+/u', ' ', $s);
        $s = preg_replace('/[^\p{L}\p{N} ]/u', '', $s);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    public function chat(Player $p, string $text): void
    {
        $text = trim((string) preg_replace('/[\x00-\x1F<>]/u', '', mb_substr($text, 0, 100)));
        if ($text === '') return;

        if ($this->state === 'drawing' && $p->id !== $this->drawerId && !$p->guessed
            && self::norm($text) === self::norm((string) $this->word)) {
            // чем быстрее угадал, тем больше очков: 50..500
            $left = max(0, $this->endsAt - time());
            $pts = (int) round(50 + 450 * ($left / max(1, $this->total)));
            $p->score += $pts;
            $p->gain = $pts;
            $p->guessed = true;
            if ($d = $this->players[$this->drawerId] ?? null) {
                $bonus = intdiv($pts, 3);
                $d->score += $bonus;
                $d->gain += $bonus;
            }
            $this->sys($p->name . ' угадал(а) слово! +' . $pts, 'good');
            $this->pushState();
            $this->checkAllGuessed();
            return;
        }

        if ($this->state === 'drawing' && $p->id === $this->drawerId) {
            $this->send($p, ['type' => 'error', 'message' => 'Ведущий не может писать в чат во время рисования']);
            return;
        }

        if ($this->state === 'drawing' && $p->guessed) {
            // угадавшие общаются между собой и с ведущим, остальным их сообщения не видны
            $m = ['type' => 'chat', 'kind' => 'private', 'name' => $p->name, 'text' => $text];
            foreach ($this->players as $q) {
                if ($q->guessed || $q->id === $this->drawerId) $this->send($q, $m);
            }
            return;
        }

        $this->say('msg', $p->name, $text);
    }

    // ---------- холст ----------

    public function draw(Player $p, array $ops): void
    {
        if ($this->state !== 'drawing' || $p->id !== $this->drawerId) return;
        $clean = [];
        foreach (array_slice($ops, 0, 100) as $o) {
            if (!is_array($o) || count($o) < 6) continue;
            $c = (string) $o[4];
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c)) continue;
            $clean[] = [
                round(max(0, min(1, (float) $o[0])), 4), round(max(0, min(1, (float) $o[1])), 4),
                round(max(0, min(1, (float) $o[2])), 4), round(max(0, min(1, (float) $o[3])), 4),
                $c, max(1, min(60, (int) $o[5])),
            ];
        }
        if (!$clean) return;
        self::$store->push($this->key('ops'), json_encode($clean), 3000);
        $this->broadcast(['type' => 'draw', 'ops' => $clean], $p->id);
    }

    public function clearCanvas(Player $p): void
    {
        if ($this->state !== 'drawing' || $p->id !== $this->drawerId) return;
        self::$store->del($this->key('ops'));
        $this->broadcast(['type' => 'clear'], $p->id);
    }
}
