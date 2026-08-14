# Дизайн: mysqlBackupAsQuery — бекап MySQL через mysqldump с разбиением на файлы

Дата: 2026-08-14
Статус: одобрено пользователем

## Цель

Добавить в `control.php` альтернативный способ бекапа MySQL: через `mysqldump --single-transaction` с разбиением итогового дампа на файлы структуры и данных по базам и таблицам. Существующий xtrabackup-флоу (`mysqlBackup()`) не изменяется.

## Вызов

Новая подкоманда в диспетчере `DockerUpriverServerBackup`:

```shell
./control.php backup mysql_as_query
```

Вызывает `DockerUpriverServerBackup::mysqlBackupAsQuery(): bool`.

## Дамп

1. Список БД получаем через `SHOW DATABASES` (в контейнере `db`), исключая системные: `information_schema`, `performance_schema`, `mysql`, `sys`.
2. Один вызов mysqldump, stdout перенаправляется в файл на хосте:

```shell
docker compose exec -T db mysqldump --host=127.0.0.1 -u root -p<MYSQL_ROOT_PASSWORD> \
  --single-transaction --databases <список БД> > data/backup/db/mysql_as_query/_dump.sql
```

3. Без `--routines`/`--events`. Триггеры остаются там, где mysqldump их пишет (в data-секции таблицы). VIEW попадают в struct-файл: временный placeholder `CREATE TABLE` для view (секция `Temporary table structure for view`) отфильтровывается, финальный `CREATE VIEW` (секция `Final view structure for view`) сохраняется.

## Разбиение дампа

PHP читает `_dump.sql` потоково, построчно (дамп может быть большим — `file_get_contents` не используется), и раскладывает по файлам:

- Заголовок дампа (комментарии и SET-настройки сессии до первой БД) → препендится в каждый `{db}/{db}.sql`.
- `CREATE DATABASE` + `USE` для базы → `{db}/{db}.sql`.
- Секции `-- ... structure for ... \`table\`` (Table structure, Final view structure) → `{db}/{table}.struct.sql`.
- Секции `-- Dumping data for table \`table\`` → `{db}/{table}.data.sql`.

Итоговая структура:

```
data/backup/db/mysql_as_query/
  {db_name}/
    {db_name}.sql              # CREATE DATABASE + USE
    {db_table_name}.struct.sql # CREATE TABLE / CREATE VIEW
    {db_table_name}.data.sql   # INSERT-ы (+ триггеры, как дампит mysqldump)
```

Текущая БД отслеживается по строкам `USE \`db\`;` (mysqldump с `--databases` всегда их генерирует), текущая таблица — по комментариям-секциям mysqldump (`-- Table structure for table \`t\``, `-- Dumping data for table \`t\``, `-- Final view structure for view \`v\``).

## Папка назначения

- `data/backup/db/mysql_as_query` создаётся, если нет (через `mkdir()` базового класса, chown `1001:1001` — как для `data/backup/db/mysql`).
- Перед каждым запуском папка очищается (`rm -rf data/backup/db/mysql_as_query/*`): каждый запуск = полный пересозданный снапшот, ротации нет.
- После успешного разбиения сырой `_dump.sql` удаляется.
- Папка автоматически попадёт в hashbackup-бекап файлов (`data/backup` не входит в исключения `filesBackup()`).

## Обработка ошибок

- Ненулевой код возврата mysqldump или отсутствие/пустота `_dump.sql` → красный `pushLog`, `return false`, частично созданные файлы удаляются.
- Лог mysqldump (stderr) пишется в `last_mysql_as_query_backup.log` в корне репозитория (по аналогии с `last_xtrabackup.log`).
- При успехе — зелёный `pushLog`, `return true`.

## Стиль и соглашения

- Код — в существующем стиле `control.php`: компактный, без строгого PSR-12, сообщения `pushLog` по-русски, shell-команды только через `shellExec()`.
- Пароль root берётся из `getEnvData()`; не выводить команду с паролем в лог.

## Тестирование

- `php -l control.php` — синтаксис.
- Ручной запуск `./control.php backup mysql_as_query` на сервере с живой БД (на машине разработки не запускаем).
