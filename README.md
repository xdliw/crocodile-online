# Крокодил-онлайн

Браузерная игра: один игрок рисует загаданное слово, остальные угадывают в чате.
PHP + WebSocket (Workerman), MySQL/MariaDB + Redis, фронтенд на Vue 3 (без React), HTML5 Canvas.

## Как устроено

```
Браузер ──HTTP :8080──▶ Workerman (2 процесса): статика public/ + JSON API (PHP)  ──▶ MySQL
        ──WS   :8081──▶ Workerman (1 процесс):  игровые комнаты в реальном времени ──▶ MySQL (итоги) + Redis (холст, чат)
```

* **Без Apache/Nginx.** Всё (и сайт, и API, и WebSocket) отдаёт один PHP-скрипт `server.php`.
  Поэтому на сервере не нужно ничего настраивать вокруг веб-сервера, чужие сервисы (например, VPN) не затрагиваются.
* **MySQL/MariaDB** — пользователи, наборы слов, результаты игр. **Redis** — история штрихов холста и чата активных комнат
  (если Redis не установлен, используется память процесса — игра работает, но история не переживёт перезапуск).
* WebSocket-процесс ровно один (`count = 1`): состояние комнат живёт в его памяти.

### Структура
| Путь | Что там |
|---|---|
| `server.php` | точка входа (HTTP + WebSocket воркеры) |
| `src/Room.php` | вся игровая логика: раунды, слова, очки, подсказки, чат, холст |
| `src/WsServer.php` | авторизация, лобби, создание/вход в комнаты, маршрутизация сообщений |
| `src/Api.php` | REST API: регистрация, вход, профиль, наборы слов, админка + раздача статики |
| `src/Store.php`, `Db.php`, `Auth.php`, `Words.php` | Redis/память, PDO, токены, слова |
| `sql/schema.sql`, `bin/install.php`, `data/*.txt` | схема БД, установщик, стандартные слова |
| `public/` | `index.html`, `css/style.css`, `js/app.js` (Vue), `js/vendor/vue.global.prod.js` |
| `vendor/workerman/` | библиотека Workerman 4.1 (MIT) — composer не нужен |
| `deploy/crocodile.service` | unit для systemd |

## Запуск локально (Ubuntu 22.04)

```bash
sudo apt update
sudo apt install -y php-cli php-mysql php-mbstring mariadb-server unzip
sudo apt install -y php-redis redis-server      # по желанию, но лучше с Redis

sudo mysql <<'SQL'
CREATE DATABASE crocodile CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'croc'@'localhost' IDENTIFIED BY 'ПРИДУМАЙТЕ_ПАРОЛЬ';
GRANT ALL PRIVILEGES ON crocodile.* TO 'croc'@'localhost';
SQL

unzip crocodile-online.zip && cd crocodile-online
cp .env.example .env && nano .env              # впишите DB_PASS и APP_SECRET
php bin/install.php admin admin ПАРОЛЬ_АДМИНА  # таблицы, слова, учётка администратора
php server.php start                           # остановка: Ctrl+C
```
Откройте http://localhost:8080. Чтобы поиграть с телефона в той же Wi-Fi сети — http://IP_НОУТБУКА:8080.

## Запуск на сервере (Hostman, Ubuntu 22.04)

### 0. Проверки (ничего не меняют)
```bash
free -h                         # свободной памяти хотя бы 300–400 МБ
sudo ss -tulnp                  # порты 8080 и 8081 не должны быть заняты (VPN обычно на других)
sudo ufw status                 # inactive или active — просто запомните
```
Если порты заняты, выберите другие и впишите их в `.env` (`HTTP_PORT`, `WS_PORT`).

### 1. Пакеты
Важно: ставим именно `php-cli`, а не `php` — метапакет `php` тянет Apache, который займёт порты 80/443.
Переменная `NEEDRESTART_MODE=l` запрещает Ubuntu автоматически перезапускать чужие службы (например, VPN) после установки.
```bash
sudo apt update
sudo env NEEDRESTART_MODE=l DEBIAN_FRONTEND=noninteractive \
  apt install -y php-cli php-mysql php-mbstring php-redis mariadb-server redis-server unzip
```
Не выполняйте `apt upgrade` и `ufw enable` — это может задеть VPN. MariaDB и Redis слушают только 127.0.0.1.

### 2. База данных
```bash
sudo mysql <<'SQL'
CREATE DATABASE crocodile CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'croc'@'localhost' IDENTIFIED BY 'ПРИДУМАЙТЕ_ПАРОЛЬ';
GRANT ALL PRIVILEGES ON crocodile.* TO 'croc'@'localhost';
SQL
```

### 3. Загрузка проекта (с ноутбука)
```bash
scp crocodile-online.zip ПОЛЬЗОВАТЕЛЬ@IP_СЕРВЕРА:~
```
На сервере:
```bash
sudo unzip ~/crocodile-online.zip -d /opt
sudo useradd --system --home /opt/crocodile-online --shell /usr/sbin/nologin croc
cd /opt/crocodile-online
sudo cp .env.example .env
sudo nano .env            # DB_PASS = пароль из шага 2; APP_SECRET = вывод `openssl rand -hex 32`
sudo chown -R croc:croc /opt/crocodile-online && sudo chmod 600 .env
sudo -u croc php bin/install.php admin admin ПАРОЛЬ_АДМИНА
```

### 4. Пробный запуск
```bash
sudo -u croc php server.php start
```
Откройте `http://IP_СЕРВЕРА:8080`. Если страница не открывается:
* `sudo ufw status` — если он **active**, откройте порты: `sudo ufw allow 8080/tcp && sudo ufw allow 8081/tcp`;
* в панели Hostman проверьте, нет ли отдельного firewall у сервера, и откройте TCP 8080 и 8081.

Остановите (Ctrl+C) и включите автозапуск.

### 5. Автозапуск через systemd
```bash
sudo cp deploy/crocodile.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now crocodile
sudo systemctl status crocodile            # должно быть active (running)
sudo journalctl -u crocodile -f            # логи
```
Обновление версии: `sudo unzip -o ~/crocodile-online.zip -d /opt && sudo chown -R croc:croc /opt/crocodile-online && sudo systemctl restart crocodile`
(файл `.env` не перезаписывается — его нет в архиве).

### Полное удаление (если понадобится)
```bash
sudo systemctl disable --now crocodile && sudo rm /etc/systemd/system/crocodile.service
sudo rm -rf /opt/crocodile-online && sudo userdel croc
sudo mysql -e "DROP DATABASE crocodile; DROP USER 'croc'@'localhost';"
```

### Про HTTPS
Сайт работает по `http://`, и браузер соединяется с WebSocket по `ws://`. Если позже включите HTTPS на этом адресе, браузер заблокирует `ws://`
(mixed content) — потребуется reverse-proxy с `wss://`. Для учебного проекта HTTP достаточно.

## Что реализовано (соответствие PZ1)
1. **Комнаты**: открытые (быстрая игра / список) и приватные (код + ссылка-приглашение `#room=КОД`).
2. **Гость** (имя без регистрации) и **аккаунт** (логин/пароль, статистика в профиле).
3. **Раунд**: ведущий — по кругу в случайном порядке, каждый рисует по разу за раунд; слово выбирается из 3 вариантов (или автоматически через 15 с).
4. **Холст** HTML5 Canvas, штрихи синхронизируются по WebSocket; вошедший позже видит уже нарисованное (история в Redis). Цвета, 3 толщины, ластик, очистка.
5. **Чат** с автопроверкой ответа (без учёта регистра, ё=е, знаков препинания). Очки 50…500 — чем быстрее, тем больше; ведущий получает треть очков угадавшего.
6. **Таймер** и подсказки: до 4 букв открываются через равные промежутки.
7. **Таблица очков** в комнате и итоговый рейтинг; результаты игр сохраняются в MySQL.
8. **Настройки владельца**: раундов 1–10, время 10–900 с (по умолчанию 100), игроков 2–15 (по умолчанию 10), набор слов (язык), открытая/приватная.
9. **Наборы слов**: стандартные (рус/англ/животные) + свои (CRUD на странице «Слова»).
10. **Профиль**: игры, победы, очки, последние партии.
11. **Роли**: игрок; владелец комнаты (кик/бан в своей комнате, переходит к другому при выходе); администратор (CRUD любых наборов и категорий, блокировка пользователей).
12. **Адаптивность**: на ПК и планшете — CSS Grid, на телефоне — media queries + Flexbox (панели «Чат/Игроки» переключаются вкладками).

## Ограничения
* Игровые комнаты живут в памяти WebSocket-процесса: при перезапуске сервера текущие игры прерываются.
* Блокировка пользователя администратором действует при его следующем входе (текущее соединение не обрывается).
* Бан в комнате привязан к игроку; гость, обновив страницу, получает новый идентификатор.

## Обновление: что изменилось

- Таймеры выбора слова (15 с) и паузы после хода (6 с) теперь тикают у всех игроков.
- Каждый раунд каждый игрок рисует ровно один раз; вошедший посреди раунда начинает со следующего. Тот, кто рисовал последним, не рисует первым в следующем раунде.
- В настройках комнаты появилось «Открывающихся букв» (0–5, не больше половины букв слова). Буквы открываются равномерно: при n буквах — через 1/(n+1), 2/(n+1), … времени раунда.
- Два новых набора слов: «Посложнее (русский)» — 200 слов, «Очень сложные (русский)» — 100 слов.

Как обновить сервер: заменить файлы (`src/Room.php`, `bin/install.php`, `public/index.html`, `public/js/app.js`, `data/ru_medium.txt`, `data/ru_hard.txt`), выполнить `php bin/install.php` (он только добавит новые наборы, остальное не тронет) и перезапустить службу: `sudo systemctl restart crocodile`. Идущие игры при перезапуске прервутся.

## HTTPS через Caddy (домен draww.duckdns.org)

Caddy слушает 80 и 443, сам получает сертификат Let's Encrypt и продлевает его, а наш сервер остаётся на 8080/8081.
Нужны: поддомен DuckDNS, указывающий на IP сервера, и свободные порты 80 и 443 (проверка: `sudo ss -tulnp | grep -E ':(80|443)\b'`).

```bash
sudo apt install -y debian-keyring debian-archive-keyring apt-transport-https curl
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
sudo apt update
sudo env NEEDRESTART_MODE=l apt install -y caddy
sudo cp /opt/crocodile-online/deploy/Caddyfile /etc/caddy/Caddyfile
sudo systemctl reload caddy
sudo systemctl status caddy
```

Затем обновите `public/js/app.js` на сервере (он теперь подключает WebSocket к `/ws` на том же адресе) и откройте `https://draww.duckdns.org`.
Если порты 80/443 закрыты файрволом: `sudo ufw allow 80/tcp && sudo ufw allow 443/tcp` (только если ufw уже включён) и проверьте файрвол в панели Hostman.
Когда HTTPS заработает, в `.env` можно поставить `BIND=127.0.0.1` и перезапустить `crocodile`: тогда 8080 и 8081 будут доступны только через Caddy.

## Обновление сервера из GitHub

После `git push` на своём компьютере на сервере достаточно одной команды:

```bash
sudo bash /opt/crocodile-online/deploy/deploy.sh            # подтянуть и сделать только нужное
sudo bash /opt/crocodile-online/deploy/deploy.sh --restart  # то же + принудительный перезапуск
```

Скрипт делает `git pull`, затем по списку изменённых файлов решает: менялись `src/`, `vendor/`, `server.php`, `config.php` — перезапускает службу; менялись `sql/`, `data/`, `bin/install.php` — запускает `php bin/install.php`; менялся только `public/` — ничего больше не нужно.
Если на сервере правили файлы вручную, скрипт остановится и покажет, что именно.
