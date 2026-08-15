# AGENTS.md

Этот файл предназначен для ИИ-агентов, работающих с репозиторием. Он описывает архитектуру, команды и соглашения проекта.

## Обзор проекта

**upriver-server** — это набор для развёртывания и администрирования PHP-хостинга на одном сервере через Docker Compose. Это НЕ прикладное приложение, а инфраструктурный репозиторий: здесь нет бизнес-кода хостингуемых сайтов (они размещаются в `data/vhosts/`, который в git не входит).

Основные компоненты:

- `control.php` — единая CLI-точка входа для всех операций администрирования (~2400 строк, PHP CLI-скрипт без внешних зависимостей, кроме `ext-curl`, `ext-mbstring`, `ext-pcntl`). Все команды администрирования идут через `./control.php <команда>`.
- `docker-compose.yaml` — описание всех сервисов. Все основные сервисы помещены в compose-профиль `main` (поэтому команды запускаются с `--profile main`).
- `docker-compose.templates.yaml` — шаблон сервиса `php8`, от которого наследуются `php8` и `php8_backup` в основном файле.
- `PHP8Dockerfile`, `CertbotDockerfile`, `ElasticDockerfile` — образы, которые собираются локально.
- `conf_for_copy/` — эталонные конфиги, которые копируются в `data/` при первом запуске `./control.php prepare`.
- `readme.md` — инструкция по первоначальному развёртыванию (на русском).

Целевая платформа: Debian 12+ (debian-like дистрибутивы), скрипт тестировался на Debian 12.

## Технологический стек

- **Язык скриптов**: PHP 8 CLI (без фреймворков, без composer-зависимостей на хосте).
- **Оркестрация**: Docker + Docker Compose v2 (плагин `docker compose`, версия 2.29.1 ставится скриптом).
- **Сервисы** (контейнеры):
  - `nginx` — фронтенд на портах 80/443, проксирует PHP на HAProxy; авто-перезагружает конфиг каждые 6 часов.
  - `haproxy` — TCP-балансировщик перед двумя php-fpm: `php8` (основной) и `php8_backup` (backup-сервер). Сокет статистики на `127.0.0.1:9900` (управление через `ncat`, используется для бесшовного перезапуска PHP).
  - `php8` / `php8_backup` — PHP 8.3 FPM (bookworm), собирается из `PHP8Dockerfile` с кучей расширений (gd, imagick, memcached, redis, swoole, mongodb, intl, ssh2 и др.), mozjpeg/jpeg-recompress, composer, встроенный cron.
  - `db` — Percona Server 8.0.35 (MySQL), порт `127.0.0.1:3306`.
  - `dbbackup` — Percona XtraBackup 8.0.35 (профиль `manual`, запускается через `docker compose run`).
  - `db_backup_preview` — отдельный Percona на `127.0.0.1:13306` для предпросмотра бекапов (профиль `db_backup_preview`).
  - `redis` — DragonflyDB (redis-совместимый), конфиг из `data/redis/conf/redis.conf`.
  - `memcached`, `rabbitmq` (с management на `127.0.0.1:15672`), `mongo` (replica set `upriver`, порт `127.0.0.1:27017`), `elastic` — Elasticsearch 7.11.1 с русским hunspell.
  - `certbot` — certbot с DNS-плагинами (cloudflare, route53 и др.); авто-renew каждые 12 часов.
- **Резервное копирование**: [Hashbackup](https://hashbackup.com/) (бинарь `./hb` скачивается скриптом) + XtraBackup для MySQL + mongodump для Mongo. Удалённое хранилище — Yandex Cloud S3 или локальная директория (ssh/b2 заявлены в меню, но не реализованы).
- **Retain (ротация версий hb)**: запускается в конце `backup backup` двумя командами. Для обычных файлов — `hb retain -s1h7d4w3m` (пофайловое хранение версий). Для `data/backup` (сеты xtrabackup/mongodump) — отдельный `hb retain -t6m`: сет атомарен на уровне директории, а пофайловый `-s` вырезает отдельные файлы из старых версий и незаметно ломает восстановление (пути `full/incrN/*` переиспользуются каждым циклом, и hb считает файлы разных циклов «версиями одного файла»). `-t6m` хранит все сеты целиком 6 месяцев.
- **Уведомления**: Discord webhook (настраивается `./control.php notify discord setup`).

## Архитектура runtime

Все данные живут в `./data/` (в `.gitignore`, создаётся скриптом `prepare`):

- `data/vhosts/<домен>/` — документруты сайтов. Nginx-конфиг `universal_domain.conf` автоматически подхватывает любой хост по имени директории: создал `data/vhosts/example.com` — сайт работает по HTTP без правки конфигов.
- Файлы-флаги в корне vhost управляют редиректами: `.to_https` (редирект на https), `.to_www`, `.to_nonwww`.
- `data/nginx/conf.d/` — SSL server-блоки, генерируются командой `certbot add`.
- `data/certbot/` — сертификаты Let's Encrypt и webroot для ACME.
- `data/mysql/`, `data/mongo/`, `data/elasticsearch/`, `data/rabbitmq/`, `data/redis/` — данные СУБД.
- `data/backup/db/mysql/{full,incr1..incr24}` — локальные копии xtrabackup (полная + до 24 инкрементальных, затем цикл сбрасывается).
- `data/hb_cache/` — конфиг и кэш Hashbackup (`dest.conf`, `key.conf`).
- `data.json`, `backup.lock` — служебные файлы скрипта (throttling периодических задач, блокировка бекапа).
- `disaster_restore.php` — генерируется после первого бекапа; самодостаточный скрипт восстановления сервера с нуля (в git не входит).

Поток запроса: клиент → nginx (80/443) → haproxy:9010 → php8:9000 (или php8_backup:9000 как backup).

## Как устроен control.php

Один файл, набор классов, в конце — диспетчер:

- `DockerUpriverServer` — точка входа, разбор аргументов. **Важно**: скрипт должен запускаться от обычного пользователя; он сам перезапускает себя через `sudo ./control.php <uid> <args>`. Первый аргумент после sudo — UID пользователя.
- `DockerUpriverServerBase` — базовый класс: `shellExec()` (proc_open с потоковым выводом), `getEnvData()` (парсинг `.env`), `pushLog()` (цветной вывод), `mkdir()`, `isContainerRunning()`.
- `DockerUpriverServerPreparer` — команда `prepare`: генерирует `.env` из `conf_for_copy/.env` (подставляя случайные пароли), ставит docker, пуллит/собирает контейнеры, создаёт директории и конфиги в `data/`.
- `DockerUpriverServerBackup` — команда `backup`: xtrabackup (полный+инкременты), mongodump, файловый бекап через Hashbackup, restore, mount/unmount, systemd-таймер, disaster_restore.
- `DockerUpriverServerCertbot` — команда `certbot`: получение сертификатов (webroot или cloudflare DNS), генерация nginx server-блока.
- `DockerUpriverServerMysql` — команда `db`: создание баз и пользователей, SQL-консоль, произвольные запросы.
- `DockerUpriverServerNginx` — `nginx reload` / `nginx test`.
- `DockerUpriverServerPhp` — `php8 reload` (USR2 php-fpm) / `php8 restart` (с выводом из-под haproxy через ncat).
- `DockerUpriverServerNotify` — Discord-уведомления.
- `CurlRequest`/`CurlResponse`, `DockerUpriverServerShellResult` — вспомогательные обёртки.

## Команды (build / run / администрирование)

Нет сборки проекта в классическом смысле и нет тестов. Основные команды (выполнять от обычного пользователя, не root):

```shell
./control.php prepare        # первичная подготовка: .env, docker, образы, конфиги (20-40 мин)
./control.php up             # docker compose --profile main up -d
./control.php down           # остановить все контейнеры профиля main
./control.php ps             # статус контейнеров
./control.php logs <svc...>  # логи сервисов (follow, tail 100)
./control.php build <svc...> # пересобрать образы
./control.php restart <svc>  # пересоздать сервис (--force-recreate)
./control.php help           # полный список команд

./control.php db db add <name>                  # создать БД
./control.php db user add <name> <db> [pass]    # создать пользователя MySQL
./control.php db console                        # SQL-консоль
./control.php nginx reload|test
./control.php php8 reload|restart
./control.php certbot add <domain...>           # сертификат через webroot + nginx-конфиг
./control.php certbot add_cloudflare <domain...>
./control.php backup backup                     # полный цикл бекапа (mysql+mongo+файлы)
./control.php backup mysql_as_query            # бекап mysql через mysqldump в data/backup/db/mysql_as_query
./control.php backup restore_mysql_table <db> <table> [ver]   # восстановить таблицу из mysqldump-бекапа
./control.php backup restore_mysql_database <db> [ver]        # восстановить базу со всеми таблицами
./control.php backup versions|mount|unmount
./control.php backup restore db [version]       # восстановить MySQL
./control.php backup restore data[:/путь] [ver] # восстановить файлы (по умолчанию vhosts)
./control.php backup systemd install            # ежечасный бекап по systemd-таймеру
```

## Соглашения по коду

- Язык комментариев, логов и документации — **русский**. Сообщения `pushLog` пишутся по-русски.
- Скрипт процедурно-императивный: длинные классы с fluent-интерфейсом (`static::create()`, сеттеры возвращают `static`), минимум типизации, код-стиль — компактный, без строгого PSR-12 (отсутствуют пробелы вокруг `=`, `.`, после `if` и т.п.). При правках следуйте существующему стилю файла.
- Все shell-команды выполняются только через `shellExec()` (он собирает stdout/stderr в `DockerUpriverServerShellResult` и умеет печатать процесс); прямой `exec`/`shell_exec` не используется, кроме редких исторических мест.
- Все пути относительные к корню репозитория (`proc_open` вызывается с cwd = директория скрипта). Не переносите скрипт из корня.
- Новые сервисы добавляются в `docker-compose.yaml` с профилем `main`, якорем логирования `*default-logging` и данными в `data/<service>/`; для `prepare` нужно добавить директории/конфиги в `DockerUpriverServerPreparer::prepareDirs()/prepareConfigs()`.

## Тестирование

Тестов нет, CI нет. Проверка изменений — ручная:

- Синтаксис PHP: `php -l control.php`.
- Конфиги docker-compose: `docker compose config`.
- Логика `prepare` имеет встроенную проверку: `checkContainer()` поднимает каждый контейнер и ждёт состояния `running` до 120 секунд.
- Не запускайте `./control.php prepare`, `up`, `backup` и т.п. на машине разработки без необходимости — команды меняют систему (ставят docker, пишут в `/lib/systemd/system`, требуют sudo).

## Безопасность

- `.env` (пароли MySQL/Redis/RabbitMQ/Mongo, ключ бекапа), `data/`, `disaster_restore.php` — в `.gitignore` и содержат секреты; **никогда не коммитьте их**. `conf_for_copy/.env` — шаблон с плейсхолдерами (`db_password`, `redis_password`...), которые `prepare` заменяет на случайные строки.
- `.env` создаётся с правами `0700`, `data/hb_cache/*` и `disaster_restore.php` — тоже `0700`.
- Скрипт работает через sudo-эскалацию и правит системные пути (`/usr/local/lib/docker/cli-plugins`, `/lib/systemd/system`) — аккуратно с любыми правками этих мест.
- Сетевые порты админки по возможности слушают только localhost (mysql 3306, mongo 27017, rabbit 15672/5672, elastic 9200, haproxy stats 9900). Сохраняйте это соглашение при добавлении портов.
- Пароли передаются в команды (`mysql -p...`, `xtrabackup --password=...`) — они видны в процесс-листе и логах; не добавляйте echo таких команд с паролями.
- `control.php` интерполирует пользовательский ввод (имена баз, домены, токены) прямо в shell/SQL — при добавлении новых команд учитывайте риск инъекций.

## Известные особенности и подводные камни

- В readme опечатки: `./controll.php` вместо `./control.php` (в разделах про БД и бекап).
- `DockerUpriverServerBase::isEmptyDir()` игнорирует переданный путь и всегда проверяет `data/mysql/data` — известный баг, не «исправляйте» его молча в чужих задачах, если это не цель задачи.
- `prepare` для `php8` chown'ит crontab в группу `systemd-timesync` — привязка к Debian-окружению.
- SSL-сертификат по умолчанию (`nginx.key`/`nginx.crt`) самоподписанный, генерируется на 10 лет; dhparam генерируется один раз и переиспользуется.
- Команда `vhosts` задекларирована в диспетчере, но не реализована.
- Хранилища бекапов ssh и Backblaze B2 в меню `backup add_destination` есть, но их обработчики (`initSsh`, `initB2`) — заглушки; реально работают Yandex Cloud и directory (hb `type dir`).
