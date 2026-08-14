# Дизайн: архивация mysql_as_query + команды restore_mysql_table / restore_mysql_database

Дата: 2026-08-14
Статус: одобрено пользователем
Продолжение: docs/superpowers/specs/2026-08-14-mysql-backup-as-query-design.md

## Цель

1. После бекапа `mysql_as_query` упаковывать разобранные sql-файлы в `backup.tar.gz` и удалять их.
2. Запускать `mysql_as_query` автоматически внутри `backup backup`, когда xtrabackup делает полный (не инкрементальный) бекап.
3. Добавить команды точечного восстановления из этого архива: `backup restore_mysql_table` и `backup restore_mysql_database`.

## 1. Архивация (доработка mysqlBackupAsQuery)

После успешного разбора дампа:

```shell
tar czf data/backup/db/mysql_as_query/backup.tar.gz -C data/backup/db/mysql_as_query .
rm -rf data/backup/db/mysql_as_query/{db-директории}   # все, кроме backup.tar.gz
```

В папке остаётся только `backup.tar.gz`. При ошибке tar — красный `pushLog`, `return false`. Порядок внутри метода: разбор → удаление `_dump.sql` → tar → удаление sql-директорий (удаление `_dump.sql` строго ДО tar, иначе сырой дамп попадёт в архив; если tar упал, sql-файлы остаются для диагностики).

## 2. Запуск при полном бекапе

- В `DockerUpriverServerBackup` добавляется свойство `private bool $lastMysqlBackupWasFull=false;`.
- `mysqlBackup()` выставляет его: `true` в ветке полного бекапа, `false` в инкрементальной.
- В кейсе `backup backup` диспетчера после успешного `mysqlBackup()`:

```php
if($this->lastMysqlBackupWasFull) {
    $ret=$this->mysqlBackupAsQuery();
    if(!$ret) {
        $this->sendNotification("Резервное копирование mysql (mysqldump) завершилось с ошибкой");
        $this->pushLog("Резервное копирование mysql (mysqldump) завершилось с ошибкой","red");
        // цикл НЕ прерываем — идем к mongo и файлам
    }
}
```

Ошибка mysql_as_query не прерывает основной цикл — только уведомление и лог.

## 3. Помощник fetchMysqlAsQueryBackup

```php
private function fetchMysqlAsQueryBackup(string $version): bool
```

- Маркер: `data/backup/db/mysql_as_query/{version}.backup`. Если маркер с запрошенной версией существует — сразу `return true` (повторный вызов без скачивания).
- Иначе:
  1. `rm -rf data/backup/db/mysql_as_query/*` (чистит и старые маркеры, и старые sql).
  2. Скачивание: `./hb get -c data/hb_cache -r {version} --orig {__DIR__}/data/backup/db/mysql_as_query` (без `-r`, если версия не передана — берётся последняя).
  3. Распаковка: `tar xzf backup.tar.gz -C data/backup/db/mysql_as_query`.
  4. Удаление `backup.tar.gz` после успешной распаковки.
  5. Создание маркера `{version}.backup` — только если версия была передана явно (для «последней версии» маркер не создаём: повторный вызов без версии всегда скачивает свежее).
- Любая ошибка на шагах 2-3 → красный лог с выводом команды, `return false`.

### Блокировка

Отдельного кода не требуется: `DockerUpriverServerBackup::run()` уже ставит `backup.lock` на любую подкоманду (`lockBackup()`) и снимает его в shutdown-обработчике (`unlockBackup()`). Параллельный запуск бекапа/restore невозможен — это существующее поведение.

## 4. Команда restore_mysql_table

```shell
./control.php backup restore_mysql_table {db_name} {table_name} [backup_version]
```

1. `fetchMysqlAsQueryBackup($version)` → при неуспехе красный лог + `sendNotification`, выход.
2. Проверка наличия `data/backup/db/mysql_as_query/{db}/{table}.struct.sql` и `{table}.data.sql`. Если нет — красный лог со списком доступных таблиц базы (или сообщение, что базы нет в бекапе), выход. Sql-файлы не трогаем.
3. Проигрывание (каждая команда — отдельная mysql-сессия):

```shell
docker compose exec -T db mysql --host=127.0.0.1 -u root -p{MYSQL_ROOT_PASSWORD} --init-command="SET FOREIGN_KEY_CHECKS=0" {db} < {struct-файл}
docker compose exec -T db mysql --host=127.0.0.1 -u root -p{MYSQL_ROOT_PASSWORD} --init-command="SET FOREIGN_KEY_CHECKS=0" {db} < {data-файл}
```

4. Ошибка любого шага → красный лог + `sendNotification`, `return false`. Успех → зелёный лог. Файлы бекапа не удаляются. Лок снимается штатно в shutdown.

## 5. Команда restore_mysql_database

```shell
./control.php backup restore_mysql_database {db_name} [backup_version]
```

Тот же каркас, но:

- Проверяем наличие папки `{db}/` в распакованном бекапе.
- Проигрываем `{db}/{db}.sql` **без** указания базы в команде mysql (файл содержит `CREATE DATABASE IF NOT EXISTS` + `USE`) — база создаётся, если её нет.
- Затем все `{db}/*.struct.sql` (по алфавиту), затем все `{db}/*.data.sql` — с `{db}` в команде и `--init-command="SET FOREIGN_KEY_CHECKS=0"`.
- Ошибка любого файла → прерываем, красный лог + уведомление, `return false`.

## 6. Help и AGENTS.md

По одной строке на команду в help (после `backup mysql_as_query`) и в блоке команд AGENTS.md.

## Обработка ошибок и краевые случаи

- Контейнер `db` не запущен (для restore-команд) → красный лог, выход до скачивания.
- Неверная версия бекапа → `./hb get` вернёт ошибку, её вывод показываем.
- Пароль root нигде не печатается: `shellExec($cmd, false)`.
- Имена БД/таблиц из аргументов пользователя интерполируются в shell — как и в остальном control.php (известное ограничение проекта), но отсекаем явный мусор: валидация `/^[A-Za-z0-9_$]+$/`, как в списке БД.

## Тестирование

- `php -l control.php`.
- Регрессия теста парсера дампа (временный `/tmp`-скрипт из прошлой итерации пересоздаём).
- Временный `/tmp`-тест для новых чистых функций: проверка маркер-логики `fetchMysqlAsQueryBackup` без hb (эмуляция: маркер существует → return true, hb не вызывается — проверяется отдельным маленьким методом или рефакторингом условия) и порядка файлов при restore database (список файлов, не само выполнение).
- Команды `restore_mysql_table` / `restore_mysql_database` end-to-end — только ручная проверка на сервере (нужны docker, hb, настроенное хранилище).
