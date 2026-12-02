<?php
/**
 * Создаёт таблицы и наполняет стандартными наборами слов.
 *   php bin/install.php                       — таблицы + слова
 *   php bin/install.php admin ЛОГИН ПАРОЛЬ    — создать/обновить администратора
 */
require __DIR__ . '/../autoload.php';

use Croc\Db;

$sets = [
    ['file' => 'ru_basic.txt',   'name' => 'Базовый (русский)',  'lang' => 'ru'],
    ['file' => 'ru_animals.txt', 'name' => 'Животные (русский)', 'lang' => 'ru'],
    ['file' => 'ru_medium.txt',  'name' => 'Посложнее (русский)', 'lang' => 'ru'],
    ['file' => 'ru_hard.txt',    'name' => 'Очень сложные (русский)', 'lang' => 'ru'],
    ['file' => 'ru_university_web.txt',   'name' => 'Университет и веб (русский)',  'lang' => 'ru'],
    ['file' => 'en_basic.txt',   'name' => 'Basic (English)',    'lang' => 'en'],
];

try {
    Db::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, "Не удалось подключиться к БД: " . $e->getMessage() . "\nПроверьте .env (DB_NAME, DB_USER, DB_PASS).\n");
    exit(1);
}

foreach (array_filter(array_map('trim', explode(';', file_get_contents(__DIR__ . '/../sql/schema.sql')))) as $sql) {
    Db::pdo()->exec($sql);
}
echo "Таблицы готовы.\n";

foreach ($sets as $s) {
    $id = Db::q('SELECT id FROM word_sets WHERE owner_id IS NULL AND name = ?', [$s['name']])->fetchColumn();
    if (!$id) {
        Db::q('INSERT INTO word_sets (name, lang, owner_id, is_public) VALUES (?,?,NULL,1)', [$s['name'], $s['lang']]);
        $id = Db::pdo()->lastInsertId();
    }
    $words = array_unique(array_filter(array_map('trim', file(__DIR__ . '/../data/' . $s['file']))));
    $st = Db::pdo()->prepare('INSERT IGNORE INTO words (set_id, word) VALUES (?, ?)');
    foreach ($words as $w) $st->execute([$id, $w]);
    echo "Набор «{$s['name']}»: " . count($words) . " слов.\n";
}

if (($argv[1] ?? '') === 'admin') {
    $login = $argv[2] ?? '';
    $pass = $argv[3] ?? '';
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $login) || strlen($pass) < 6) {
        fwrite(STDERR, "Использование: php bin/install.php admin ЛОГИН ПАРОЛЬ (логин: латиница/цифры/_, пароль от 6 символов)\n");
        exit(1);
    }
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $exists = Db::q('SELECT id FROM users WHERE username = ?', [$login])->fetchColumn();
    if ($exists) {
        Db::q("UPDATE users SET password_hash = ?, role = 'admin', is_banned = 0 WHERE id = ?", [$hash, $exists]);
    } else {
        Db::q("INSERT INTO users (username, password_hash, display_name, role) VALUES (?,?,?, 'admin')", [$login, $hash, $login]);
    }
    echo "Администратор «{$login}» готов.\n";
}
