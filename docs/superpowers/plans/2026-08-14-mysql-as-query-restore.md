# mysql_as_query: архивация + restore_mysql_table / restore_mysql_database — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Упаковывать результат `mysql_as_query` в `backup.tar.gz`, запускать его при полном xtrabackup-бекапе и добавить команды `./control.php backup restore_mysql_table {db} {table} [version]` и `./control.php backup restore_mysql_database {db} [version]`.

**Architecture:** Доработка класса `DockerUpriverServerBackup` в control.php: новый метод `archiveMysqlAsQuery()` (tar + удаление sql), флаг `$lastMysqlBackupWasFull` в `mysqlBackup()` + вызов в кейсе `backup backup`, помощник `fetchMysqlAsQueryBackup()` (скачивание через hashbackup с маркером версии) и два restore-метода, использующие приватный `playMysqlFile()`.

**Tech Stack:** PHP 8 CLI (без зависимостей), Docker Compose, tar, hashbackup (`./hb get`).

**Спека:** `docs/superpowers/specs/2026-08-14-mysql-as-query-restore-design.md`

## Global Constraints

- Язык сообщений `pushLog` и комментариев — русский.
- Код-стиль control.php — компактный, без строгого PSR-12 (без пробелов вокруг `=`, `.`, после `if`).
- Shell-команды только через `$this->shellExec()`; команды с паролем — с `$printProcess=false`.
- Все пути относительные к корню репозитория.
- Имена БД/таблиц/версий из аргументов валидировать: БД и таблицы — `/^[A-Za-z0-9_$]+$/`, версия — `/^\d+$/`.
- Работаем на ветке main; коммиты по задачам уже разрешены пользователем в этой сессии.
- НЕ запускать docker-команды и restore/backup-команды на машине разработки — верификация через `php -l` и `/tmp`-тесты чистой логики (docker отсутствует/недоступен).
- Временные тесты живут в /tmp и НЕ добавляются в git.

---

### Task 1: Архивация mysql_as_query + запуск при полном бекапе

**Files:**
- Modify: `control.php` — класс `DockerUpriverServerBackup`: свойство у строки 1426 (`private $maxIncrBackups=3;`), методы `mysqlBackup()` (~1689-1748), `mysqlBackupAsQuery()` (1835-1893), кейс `case "backup":` диспетчера (2285-2327)
- Create: `/tmp/test_mysql_archive.php` (временный тест)

**Interfaces:**
- Consumes: существующие `mysqlBackupAsQuery()`, `mysqlBackup()`, `$this->shellExec()`, `$this->isDir()`, `$this->isFile()`.
- Produces: `public function archiveMysqlAsQuery(string $targetDir): bool` — пакует содержимое `$targetDir` в `{$targetDir}/backup.tar.gz` и удаляет все поддиректории; `private bool $lastMysqlBackupWasFull` — читается кейсом `backup backup`.

- [ ] **Step 1: Падающий тест архивации `/tmp/test_mysql_archive.php`**

```php
<?php
// Временный тест архивации mysql_as_query. Запускать из корня репозитория: php /tmp/test_mysql_archive.php
if(!is_file(".env")) {
    touch(".env"); // DockerUpriverServerNotify в конструкторе читает .env
}
include "/home/vallefor/git-projects/upriver-server/control.php";

function check($cond, $msg) {
    if(!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$target="/tmp/upriver_mysql_as_query_arc";
shell_exec("rm -rf ".escapeshellarg($target));
mkdir("{$target}/testdb1", 0777, true);
mkdir("{$target}/testdb2", 0777, true);
file_put_contents("{$target}/testdb1/testdb1.sql", "CREATE DATABASE testdb1;\n");
file_put_contents("{$target}/testdb1/users.struct.sql", "CREATE TABLE users (id int);\n");
file_put_contents("{$target}/testdb1/users.data.sql", "INSERT INTO users VALUES (1);\n");
file_put_contents("{$target}/testdb2/orders.struct.sql", "CREATE TABLE orders (id int);\n");

$backup=DockerUpriverServerBackup::create();
$ret=$backup->archiveMysqlAsQuery($target);

check($ret === true, "archiveMysqlAsQuery вернул true");
check(is_file("{$target}/backup.tar.gz"), "backup.tar.gz создан");
check(!is_dir("{$target}/testdb1"), "директория testdb1 удалена");
check(!is_dir("{$target}/testdb2"), "директория testdb2 удалена");

$listing=shell_exec("tar tzf ".escapeshellarg("{$target}/backup.tar.gz"));
check(strpos($listing, "testdb1/users.struct.sql") !== false, "в архиве есть testdb1/users.struct.sql");
check(strpos($listing, "testdb2/orders.struct.sql") !== false, "в архиве есть testdb2/orders.struct.sql");
check(strpos($listing, "backup.tar.gz") === false, "архив не содержит сам себя");

$ret=$backup->archiveMysqlAsQuery("/tmp/upriver_no_such_dir_12345");
check($ret === false, "несуществующая директория -> false");

shell_exec("rm -rf ".escapeshellarg($target));
echo "Все проверки пройдены\n";
```

Run: `php /tmp/test_mysql_archive.php`
Expected: FAIL — `Error: Call to undefined method DockerUpriverServerBackup::archiveMysqlAsQuery()`

- [ ] **Step 2: Метод archiveMysqlAsQuery**

Добавить в `DockerUpriverServerBackup` сразу после `mysqlBackupAsQuery()` (после строки 1893):

```php
    public function archiveMysqlAsQuery(string $targetDir): bool
    {
        if(!$this->isDir($targetDir)) {
            $this->pushLog("Директория {$targetDir} не найдена, архивировать нечего","red");
            return false;
        }
        $this->pushLog("Архивирую {$targetDir} в backup.tar.gz");
        $res=$this->shellExec("tar czf {$targetDir}/backup.tar.gz -C {$targetDir} .", false);
        if(!$res->isOk() || !$this->isFile("{$targetDir}/backup.tar.gz")) {
            $this->pushLog("Архивация mysql_as_query завершилась с ошибкой","red");
            return false;
        }
        $this->shellExec("find {$targetDir} -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} +", false);
        return true;
    }
```

GNU tar сам пропускает создаваемый архив при упаковке (`file is the archive; not dumped`), поэтому `backup.tar.gz` внутрь не попадает.

- [ ] **Step 3: Подключение архивации в конец mysqlBackupAsQuery**

Найти хвост метода `mysqlBackupAsQuery()` (учесть: после Step 2 строки сместились — ориентируйтесь по содержимому, а не номерам):

```php
        unlink($dumpFile);
        $this->pushLog("Резервное копирование mysql (mysqldump) успешно завершено. Файлы в {$targetDir}","green");
        return true;
```

и заменить на:

```php
        unlink($dumpFile);
        if(!$this->archiveMysqlAsQuery($targetDir)) {
            return false;
        }
        $this->pushLog("Резервное копирование mysql (mysqldump) успешно завершено. Архив {$targetDir}/backup.tar.gz","green");
        return true;
```

- [ ] **Step 4: Флаг полного бекапа**

После строки 1426 (`private $maxIncrBackups=3;`) добавить:

```php
    private bool $lastMysqlBackupWasFull=false;
```

В `mysqlBackup()` в инкрементальной ветке после строки 1710 (`$this->pushLog("Запускаю инкрементальное резервное копирование...")`) добавить:

```php
            $this->lastMysqlBackupWasFull=false;
```

В ветке полного бекапа после строки 1732 (`$this->pushLog("Запускаю резервное копирование при помощи xtrabackup...")`) добавить:

```php
            $this->lastMysqlBackupWasFull=true;
```

- [ ] **Step 5: Вызов в кейсе `backup backup`**

В кейсе `case "backup":` диспетчера `DockerUpriverServerBackup::run()` найти блок (ориентируйтесь по содержимому — номера строк сместились после предыдущих правок):

```php
                    $ret=$this->mysqlBackup();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование mysql завершилось с ошибкой");
                        $this->pushLog("Резервное копирование mysql завершилось с ошибкой","red");
                        return;
                    }
```

и сразу после него (перед `$ret=$this->mongoDbBackup();`) вставить:

```php
                    if($this->lastMysqlBackupWasFull) {
                        $this->pushLog("xtrabackup был полным — запускаю бекап mysql через mysqldump (mysql_as_query)");
                        $ret=$this->mysqlBackupAsQuery();
                        if(!$ret) {
                            $this->sendNotification("Резервное копирование mysql (mysqldump) завершилось с ошибкой");
                            $this->pushLog("Резервное копирование mysql (mysqldump) завершилось с ошибкой","red");
                        }
                    }
```

Ошибка намеренно НЕ прерывает основной цикл (решение из спеки).

- [ ] **Step 6: Проверки**

Run: `php -l control.php && php /tmp/test_mysql_archive.php`
Expected: синтаксис OK; все `OK: ...` и `Все проверки пройдены`

- [ ] **Step 7: Commit**

```bash
git add control.php
git commit -m "feat: архивация mysql_as_query в backup.tar.gz + запуск при полном xtrabackup-бекапе"
```

---

### Task 2: fetchMysqlAsQueryBackup — скачивание и распаковка с маркером версии

**Files:**
- Modify: `control.php` — класс `DockerUpriverServerBackup`, после `archiveMysqlAsQuery()`
- Create: `/tmp/test_mysql_fetch.php` (временный тест)

**Interfaces:**
- Consumes: `$this->hbDir` (строка 1427, `data/hb_cache`), `$this->mkdir()`, `$this->isDir()`, `$this->isFile()`, `$this->shellExec()`.
- Produces: `public function fetchMysqlAsQueryBackup(string $version): bool` — используется restore-методами Task 3. Контракт: маркер `data/backup/db/mysql_as_query/{version}.backup` есть → `true` без скачивания; иначе чистит папку, качает через hb, распаковывает, удаляет tar, создаёт маркер (только если `$version !== ""`).

- [ ] **Step 1: Реализация метода**

```php
    public function fetchMysqlAsQueryBackup(string $version): bool
    {
        $targetDir="data/backup/db/mysql_as_query";
        if($version!=="" && !preg_match('/^\d+$/', $version)) {
            $this->pushLog("Некорректная версия бекапа: {$version}","red");
            return false;
        }
        $marker="{$targetDir}/{$version}.backup";
        if($version!=="" && $this->isFile($marker)) {
            $this->pushLog("Файлы бекапа версии {$version} уже скачаны, использую их");
            return true;
        }
        if(!$this->isDir($targetDir)) {
            $this->mkdir([$targetDir]);
        }
        $this->pushLog("Удаляю старые файлы mysql_as_query (если были)");
        $this->shellExec("rm -rf {$targetDir}/*", false);

        $addVer=$version!==""?" -r {$version}":"";
        $this->pushLog("Скачиваю backup.tar.gz из бекапа".($version!==""?" версии {$version}":" (последняя версия)"));
        $res=$this->shellExec("./hb get -c {$this->hbDir}{$addVer} --orig ".__DIR__."/{$targetDir}", false, true);
        if(!$res->isOk() || !$this->isFile("{$targetDir}/backup.tar.gz")) {
            $this->pushLog($res->getArrRetAsString());
            $this->pushLog("Не удалось скачать backup.tar.gz из бекапа","red");
            return false;
        }
        $this->pushLog("Распаковываю backup.tar.gz");
        $res=$this->shellExec("tar xzf {$targetDir}/backup.tar.gz -C {$targetDir}", false);
        if(!$res->isOk()) {
            $this->pushLog("Не удалось распаковать backup.tar.gz","red");
            return false;
        }
        unlink("{$targetDir}/backup.tar.gz");
        if($version!=="") {
            touch($marker);
            $this->pushLog("Создан маркер версии {$marker}");
        }
        return true;
    }
```

- [ ] **Step 2: Тест маркер-логики `/tmp/test_mysql_fetch.php`**

hb на машине разработки нет, поэтому тестируем только путь «маркер есть → true без вызова hb» и «невалидная версия → false»:

```php
<?php
// Временный тест fetchMysqlAsQueryBackup. Запускать из корня репозитория: php /tmp/test_mysql_fetch.php
if(!is_file(".env")) {
    touch(".env");
}
include "/home/vallefor/git-projects/upriver-server/control.php";

function check($cond, $msg) {
    if(!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$targetDir="data/backup/db/mysql_as_query";
$dirExisted=is_dir($targetDir);

$backup=DockerUpriverServerBackup::create();

// невалидная версия — false без всяких обращений к диску/hb
check($backup->fetchMysqlAsQueryBackup("1; rm -rf /") === false, "невалидная версия -> false");
check($backup->fetchMysqlAsQueryBackup("abc") === false, "нечисловая версия -> false");

// маркер есть -> true (hb не вызывается: если бы вызвался, тест упал бы — ./hb нет)
if(!$dirExisted) {
    mkdir($targetDir, 0777, true);
}
touch("{$targetDir}/777.backup");
check($backup->fetchMysqlAsQueryBackup("777") === true, "маркер версии 777 есть -> true без скачивания");

// чистим только то, что создали
unlink("{$targetDir}/777.backup");
if(!$dirExisted) {
    rmdir($targetDir);
}
echo "Все проверки пройдены\n";
```

Run: `php /tmp/test_mysql_fetch.php`
Expected: все `OK: ...` и `Все проверки пройдены`

- [ ] **Step 3: Проверка синтаксиса**

Run: `php -l control.php`
Expected: `No syntax errors detected`

- [ ] **Step 4: Commit**

```bash
git add control.php
git commit -m "feat: скачивание и распаковка mysql_as_query бекапа с маркером версии (fetchMysqlAsQueryBackup)"
```

---

### Task 3: restoreMysqlTable и restoreMysqlDatabase

**Files:**
- Modify: `control.php` — класс `DockerUpriverServerBackup`, после `fetchMysqlAsQueryBackup()`
- Create: `/tmp/test_mysql_restore_validation.php` (временный тест)

**Interfaces:**
- Consumes: `fetchMysqlAsQueryBackup(string $version): bool` (Task 2), `$this->isContainerRunning("db")`, `$this->getEnvData()`, `$this->isDir()`, `$this->isFile()`, `$this->shellExec()`.
- Produces:
  - `private function playMysqlFile(string $file, string $db=""): bool`
  - `public function restoreMysqlTable(string $db, string $table, string $version): bool`
  - `public function restoreMysqlDatabase(string $db, string $version): bool`
  Вызываются диспетчером в Task 4. Валидация имён (`/^[A-Za-z0-9_$]+$/`) — ПЕРВЫМ шагом, до проверки контейнера (иначе не тестируется без docker).

- [ ] **Step 1: Тест валидации `/tmp/test_mysql_restore_validation.php`**

На машине разработки docker недоступен, поэтому тестируем только то, что отрабатывает до обращения к docker/hb — валидацию имён:

```php
<?php
// Временный тест валидации restore-методов. Запускать из корня репозитория: php /tmp/test_mysql_restore_validation.php
if(!is_file(".env")) {
    touch(".env");
}
include "/home/vallefor/git-projects/upriver-server/control.php";

function check($cond, $msg) {
    if(!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

$backup=DockerUpriverServerBackup::create();

check($backup->restoreMysqlTable("bad;db", "users", "1") === false, "restoreMysqlTable: инъекция в имени БД -> false");
check($backup->restoreMysqlTable("testdb", "bad`table", "1") === false, "restoreMysqlTable: инъекция в имени таблицы -> false");
check($backup->restoreMysqlTable("", "users", "1") === false, "restoreMysqlTable: пустая БД -> false");
check($backup->restoreMysqlTable("testdb", "", "1") === false, "restoreMysqlTable: пустая таблица -> false");
check($backup->restoreMysqlDatabase("bad;db", "1") === false, "restoreMysqlDatabase: инъекция в имени БД -> false");
check($backup->restoreMysqlDatabase("", "1") === false, "restoreMysqlDatabase: пустая БД -> false");

echo "Все проверки пройдены\n";
```

Run: `php /tmp/test_mysql_restore_validation.php`
Expected: FAIL — `Error: Call to undefined method DockerUpriverServerBackup::restoreMysqlTable()`

- [ ] **Step 2: Реализация методов**

```php
    private function playMysqlFile(string $file, string $db=""): bool
    {
        $env=$this->getEnvData();
        $res=$this->shellExec("docker compose exec -T db mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} --init-command=\"SET FOREIGN_KEY_CHECKS=0\"".($db!==""?" {$db}":"")." < {$file}", false);
        return $res->isOk();
    }
    public function restoreMysqlTable(string $db, string $table, string $version): bool
    {
        if(!preg_match('/^[A-Za-z0-9_$]+$/', $db) || !preg_match('/^[A-Za-z0-9_$]+$/', $table)) {
            $this->pushLog("Некорректное имя базы или таблицы","red");
            return false;
        }
        $targetDir="data/backup/db/mysql_as_query";
        if(!$this->isContainerRunning("db")) {
            $this->pushLog("Контейнер db не запущен","red");
            return false;
        }
        if(!$this->fetchMysqlAsQueryBackup($version)) {
            return false;
        }
        $structFile="{$targetDir}/{$db}/{$table}.struct.sql";
        $dataFile="{$targetDir}/{$db}/{$table}.data.sql";
        if(!$this->isFile($structFile) || !$this->isFile($dataFile)) {
            $this->pushLog("В бекапе не найдена таблица {$table} базы {$db}","red");
            $dbDir="{$targetDir}/{$db}";
            if($this->isDir($dbDir)) {
                $this->pushLog("Доступные таблицы базы {$db} в бекапе:");
                foreach (glob("{$dbDir}/*.struct.sql") as $f) {
                    $this->pushLog(basename($f, ".struct.sql"));
                }
            } else {
                $this->pushLog("В бекапе нет базы {$db}");
            }
            return false;
        }
        $this->pushLog("Восстанавливаю структуру таблицы {$table} в базе {$db}");
        if(!$this->playMysqlFile($structFile, $db)) {
            $this->pushLog("Ошибка восстановления структуры таблицы {$table}","red");
            return false;
        }
        $this->pushLog("Восстанавливаю данные таблицы {$table}");
        if(!$this->playMysqlFile($dataFile, $db)) {
            $this->pushLog("Ошибка восстановления данных таблицы {$table}","red");
            return false;
        }
        $this->pushLog("Таблица {$db}.{$table} успешно восстановлена из бекапа".($version!==""?" версии {$version}":""),"green");
        return true;
    }
    public function restoreMysqlDatabase(string $db, string $version): bool
    {
        if(!preg_match('/^[A-Za-z0-9_$]+$/', $db)) {
            $this->pushLog("Некорректное имя базы","red");
            return false;
        }
        $targetDir="data/backup/db/mysql_as_query";
        if(!$this->isContainerRunning("db")) {
            $this->pushLog("Контейнер db не запущен","red");
            return false;
        }
        if(!$this->fetchMysqlAsQueryBackup($version)) {
            return false;
        }
        $dbDir="{$targetDir}/{$db}";
        $dbFile="{$dbDir}/{$db}.sql";
        if(!$this->isFile($dbFile)) {
            $this->pushLog("В бекапе не найдена база {$db}","red");
            return false;
        }
        $this->pushLog("Создаю базу {$db} (если её нет)");
        if(!$this->playMysqlFile($dbFile)) {
            $this->pushLog("Ошибка проигрывания {$db}.sql","red");
            return false;
        }
        $structs=glob("{$dbDir}/*.struct.sql")?:[];
        sort($structs);
        foreach ($structs as $f) {
            $table=basename($f, ".struct.sql");
            $this->pushLog("Восстанавливаю структуру таблицы {$table}");
            if(!$this->playMysqlFile($f, $db)) {
                $this->pushLog("Ошибка восстановления структуры таблицы {$table}","red");
                return false;
            }
        }
        $datas=glob("{$dbDir}/*.data.sql")?:[];
        sort($datas);
        foreach ($datas as $f) {
            $table=basename($f, ".data.sql");
            $this->pushLog("Восстанавливаю данные таблицы {$table}");
            if(!$this->playMysqlFile($f, $db)) {
                $this->pushLog("Ошибка восстановления данных таблицы {$table}","red");
                return false;
            }
        }
        $this->pushLog("База {$db} успешно восстановлена из бекапа".($version!==""?" версии {$version}":""),"green");
        return true;
    }
```

Порядок осознанный: сначала ВСЕ структуры, потом ВСЕ данные (создание таблиц не упирается в данные соседних); FK-проверки отключены в каждой сессии через `--init-command`.

- [ ] **Step 3: Проверки**

Run: `php -l control.php && php /tmp/test_mysql_restore_validation.php`
Expected: синтаксис OK; все `OK: ...` и `Все проверки пройдены`

- [ ] **Step 4: Commit**

```bash
git add control.php
git commit -m "feat: восстановление таблицы/базы из mysql_as_query бекапа (restoreMysqlTable, restoreMysqlDatabase)"
```

---

### Task 4: Кейсы диспетчера, help, AGENTS.md

**Files:**
- Modify: `control.php` — `DockerUpriverServerBackup::run()`, кейс добавить после `break;` кейса `mysql_as_query` (ориентир по содержимому: `case "mysql_as_query":`); help — после строки с `backup mysql_as_query` (ориентир по содержимому; номера строк сместились после Task 1-3)
- Modify: `AGENTS.md` — блок команд после строки про `backup mysql_as_query`

**Interfaces:**
- Consumes: `restoreMysqlTable(string $db, string $table, string $version): bool`, `restoreMysqlDatabase(string $db, string $version): bool` (Task 3).
- Produces: команды `backup restore_mysql_table {db} {table} [version]` и `backup restore_mysql_database {db} [version]`.

- [ ] **Step 1: Кейсы в диспетчере**

После `break;` кейса `mysql_as_query` добавить:

```php
                case "restore_mysql_table":
                    $db=$this->args[2] ?? "";
                    $table=$this->args[3] ?? "";
                    $version=$this->args[4] ?? "";
                    if($db==="" || $table==="") {
                        $this->pushLog("Использование: backup restore_mysql_table {db_name} {table_name} [backup_version]","red");
                        break;
                    }
                    if(!$this->restoreMysqlTable($db, $table, $version)) {
                        $this->sendNotification("Восстановление таблицы {$db}.{$table} из бекапа завершилось с ошибкой");
                    }
                    break;
                case "restore_mysql_database":
                    $db=$this->args[2] ?? "";
                    $version=$this->args[3] ?? "";
                    if($db==="") {
                        $this->pushLog("Использование: backup restore_mysql_database {db_name} [backup_version]","red");
                        break;
                    }
                    if(!$this->restoreMysqlDatabase($db, $version)) {
                        $this->sendNotification("Восстановление базы {$db} из бекапа завершилось с ошибкой");
                    }
                    break;
```

- [ ] **Step 2: Строки в help**

После строки help с `backup mysql_as_query` (ориентир по содержимому) добавить (строки короче 60 символов — ограничение `addDelimiter`):

```php
        $this->pushLog($this->addDelimiter("backup restore_mysql_table [db] [table] [ver?]",  "восстановить таблицу из mysqldump-бекапа"));
        $this->pushLog($this->addDelimiter("backup restore_mysql_database [db] [ver?]",  "восстановить базу со всеми таблицами из mysqldump-бекапа"));
```

- [ ] **Step 3: Строки в AGENTS.md**

После строки `./control.php backup mysql_as_query ...` добавить:

```
./control.php backup restore_mysql_table <db> <table> [ver]   # восстановить таблицу из mysqldump-бекапа
./control.php backup restore_mysql_database <db> [ver]        # восстановить базу со всеми таблицами
```

- [ ] **Step 4: Проверки**

Run: `php -l control.php && grep -n "restore_mysql_table\|restore_mysql_database" control.php AGENTS.md`
Expected: синтаксис OK; grep находит кейсы диспетчера, строки help и строки AGENTS.md

- [ ] **Step 5: Commit**

```bash
git add control.php AGENTS.md
git commit -m "feat: команды backup restore_mysql_table и restore_mysql_database (help, диспетчер, AGENTS.md)"
```

---

### Task 5: Финальная ручная проверка на сервере (выполняет пользователь)

На машине разработки команды не запускаем. После деплоя на сервер:

- [ ] **Step 1:** `./control.php backup mysql_as_query` — в `data/backup/db/mysql_as_query` должен остаться только `backup.tar.gz`; `tar tzf` показывает структуру `{db}/{db}.sql`, `*.struct.sql`, `*.data.sql`
- [ ] **Step 2:** `./control.php backup restore_mysql_table <db> <table>` (последняя версия) — таблица пересоздана, данные на месте; повторный запуск с явной версией не качает заново (сообщение «уже скачаны»), с другой версией — перекачивает
- [ ] **Step 3:** `./control.php backup restore_mysql_database <db>` на тестовой БД
- [ ] **Step 4:** Удалить временные тесты: `rm -f /tmp/test_mysql_archive.php /tmp/test_mysql_fetch.php /tmp/test_mysql_restore_validation.php`
