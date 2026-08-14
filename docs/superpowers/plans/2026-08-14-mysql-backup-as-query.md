# mysqlBackupAsQuery Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Добавить в `control.php` команду `./control.php backup mysql_as_query`, которая бекапит MySQL через `mysqldump --single-transaction` и раскладывает дамп на файлы `{db}/{db}.sql`, `{db}/{table}.struct.sql`, `{db}/{table}.data.sql` в `data/backup/db/mysql_as_query`.

**Architecture:** Один новый публичный метод `mysqlBackupAsQuery()` в классе `DockerUpriverServerBackup` (control.php) делает дамп через `docker compose exec -T db mysqldump`, затем вызывает `splitMysqlDumpToFiles()` — потоковый построчный парсер дампа. Существующий xtrabackup-флоу (`mysqlBackup()`) не меняется.

**Tech Stack:** PHP 8 CLI (без зависимостей), Docker Compose, mysqldump из контейнера `db` (percona:ps-8.0.35-27).

**Спека:** `docs/superpowers/specs/2026-08-14-mysql-backup-as-query-design.md`

## Global Constraints

- Язык комментариев и сообщений `pushLog` — русский.
- Код-стиль — как в control.php: компактный, без строгого PSR-12 (без пробелов вокруг `=`, `.`, после `if`).
- Shell-команды только через `$this->shellExec()` (сигнатура: `shellExec(string $cmd, $printProcess=true, $printToTempFile=false): DockerUpriverServerShellResult`).
- Пароль root НЕ выводить в лог: команды с паролем вызывать с `$printProcess=false` (или `false, true`).
- Все пути относительные к корню репозитория (cwd при выполнении — директория скрипта).
- В git НЕ коммитить без явного подтверждения пользователя — шаги «Commit» выполнять только после его согласия.
- Системные БД исключаем из дампа: `information_schema`, `performance_schema`, `mysql`, `sys`.
- Проект не имеет тестовой инфраструктуры; проверка парсера делается самодостаточным PHP-скриптом в `/tmp` (в репозиторий не добавляется).

---

### Task 1: Защита диспетчера от запуска при include + падающий тест парсера

Сейчас в конце control.php (строки 2356-2359) диспетчер запускается безусловно, поэтому подключить файл из тестового скрипта нельзя (сработает sudo-эскалация). Оборачиваем запуск в проверку «запущен ли файл напрямую». Это не меняет поведение при обычном запуске (`./control.php ...` и `sudo ./control.php ...` — `realpath($argv[0])` резолвится в тот же файл).

**Files:**
- Modify: `control.php:2356-2359`
- Create: `/tmp/upriver_test_dump.sql` (фикстура, временная)
- Create: `/tmp/test_mysql_split.php` (тест, временный)

**Interfaces:**
- Consumes: ничего из других задач.
- Produces: возможность `include "control.php"` без запуска диспетчера — используется тестом в Task 1 и Task 2.

- [ ] **Step 1: Оборачиваем диспетчер в guard**

В `control.php` заменить хвост файла:

```php
array_shift($argv);
DockerUpriverServer::create()
    ->setArgs($argv)
    ->run();
```

на:

```php
if(realpath($_SERVER["argv"][0] ?? "") === __FILE__) {
    array_shift($argv);
    DockerUpriverServer::create()
        ->setArgs($argv)
        ->run();
}
```

- [ ] **Step 2: Проверка, что обычный запуск не сломался**

Run: `php -l control.php && php control.php help | head -5`
Expected: синтаксис OK, выводится help (начинается со строки `docker`).

- [ ] **Step 3: Создаём фикстуру дампа `/tmp/upriver_test_dump.sql`**

```sql
-- MySQL dump 10.13  Distrib 8.0.35, for Linux (x86_64)
--
-- Host: 127.0.0.1    Database: testdb1
-- ------------------------------------------------------
-- Server version	8.0.35

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Current Database: `testdb1`
--

CREATE DATABASE /*!32312 IF NOT EXISTS*/ `testdb1` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;

USE `testdb1`;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
CREATE TABLE `users` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'Иван'),(2,'Мария');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Temporary table structure for view `v_users`
--

DROP TABLE IF EXISTS `v_users`;
/*!50001 CREATE TABLE `v_users` (
  `id` int,
  `name` varchar(255)
) ENGINE=MyISAM */;

--
-- Final view structure for view `v_users`
--

/*!50001 DROP TABLE IF EXISTS `v_users`*/;
/*!50001 CREATE VIEW `v_users` AS SELECT `users`.`id` AS `id`, `users`.`name` AS `name` FROM `users` */;

--
-- Current Database: `testdb2`
--

CREATE DATABASE /*!32312 IF NOT EXISTS*/ `testdb2` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;

USE `testdb2`;

--
-- Table structure for table `orders`
--

DROP TABLE IF EXISTS `orders`;
CREATE TABLE `orders` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Dumping data for table `orders`
--

LOCK TABLES `orders` WRITE;
UNLOCK TABLES;

-- Dump completed on 2026-08-14 12:00:00
```

(Фикстура повторяет реальный формат mysqldump 8.0 с `--databases`: секция `Final view structure` идёт в конце того же блока `Current Database`, новый `USE` при этом НЕ генерируется.)

- [ ] **Step 4: Создаём тест `/tmp/test_mysql_split.php`**

```php
<?php
// Временный тест парсера дампа. Запускать из корня репозитория: php /tmp/test_mysql_split.php
if(!is_file(".env")) {
    touch(".env"); // DockerUpriverServerNotify в конструкторе читает .env
}
include "/home/vallefor/git-projects/upriver-server/control.php"; // guard диспетчера (Task 1) не даёт ему запуститься

$target="/tmp/upriver_mysql_as_query";
shell_exec("rm -rf ".escapeshellarg($target));

$ret=DockerUpriverServerBackup::create()->splitMysqlDumpToFiles("/tmp/upriver_test_dump.sql", $target);

function check($cond, $msg) {
    if(!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "OK: {$msg}\n";
}

check($ret === true, "splitMysqlDumpToFiles вернул true");

$dbSql=file_get_contents("{$target}/testdb1/testdb1.sql");
check(strpos($dbSql, "40101 SET NAMES utf8mb4") !== false, "testdb1.sql содержит заголовок дампа");
check(strpos($dbSql, "CREATE DATABASE") !== false, "testdb1.sql содержит CREATE DATABASE");
check(strpos($dbSql, "USE `testdb1`;") !== false, "testdb1.sql содержит USE");

$struct=file_get_contents("{$target}/testdb1/users.struct.sql");
check(strpos($struct, "CREATE TABLE `users`") !== false, "users.struct.sql содержит CREATE TABLE");

$data=file_get_contents("{$target}/testdb1/users.data.sql");
check(strpos($data, "INSERT INTO `users`") !== false, "users.data.sql содержит INSERT");
check(strpos($data, "CREATE TABLE") === false, "users.data.sql НЕ содержит CREATE TABLE");

$view=file_get_contents("{$target}/testdb1/v_users.struct.sql");
check(strpos($view, "CREATE VIEW") !== false, "v_users.struct.sql содержит CREATE VIEW");
check(strpos($view, "ENGINE=MyISAM") === false, "v_users.struct.sql НЕ содержит временный placeholder");

check(is_file("{$target}/testdb2/orders.struct.sql"), "testdb2/orders.struct.sql создан");
check(is_file("{$target}/testdb2/testdb2.sql"), "testdb2/testdb2.sql создан");

echo "Все проверки пройдены\n";
```

- [ ] **Step 5: Запустить тест — он должен упасть**

Run: `php /tmp/test_mysql_split.php`
Expected: FAIL — `Error: Call to undefined method DockerUpriverServerBackup::splitMysqlDumpToFiles()`

- [ ] **Step 6: Commit (только с подтверждения пользователя)**

```bash
git add control.php
git commit -m "chore: запуск диспетчера control.php только при прямом вызове файла"
```

---

### Task 2: Метод splitMysqlDumpToFiles — потоковый разбор дампа

**Files:**
- Modify: `control.php` — класс `DockerUpriverServerBackup`, добавить метод сразу после `mysqlBackup()` (после строки 1748)

**Interfaces:**
- Consumes: guard из Task 1 (тест инклюдит control.php).
- Produces: `public function splitMysqlDumpToFiles(string $dumpFile, string $targetDir): bool` — вызывается из `mysqlBackupAsQuery()` в Task 3. `$targetDir` должен существовать; поддиректории баз метод создаёт сам.

- [ ] **Step 1: Реализация метода**

Добавить в класс `DockerUpriverServerBackup` после метода `mysqlBackup()`:

```php
    public function splitMysqlDumpToFiles(string $dumpFile, string $targetDir): bool
    {
        $handle=fopen($dumpFile, "r");
        if(!$handle) {
            $this->pushLog("Не удалось открыть файл дампа {$dumpFile}","red");
            return false;
        }
        $header="";
        $dbBuffer="";
        $curDb="";
        $curFile=null;
        $mode="header"; // header|db_head|table|skip
        $writtenDbs=0;
        while(($line=fgets($handle))!==false) {
            if(preg_match('/^-- Current Database: `(.+)`/', $line, $m)) {
                if($curFile) {
                    fclose($curFile);
                    $curFile=null;
                }
                $curDb=$m[1];
                $dbBuffer=$line;
                $mode="db_head";
                continue;
            }
            if($mode==="db_head") {
                $dbBuffer.=$line;
                if(preg_match('/^USE `(.+)`;/', $line)) {
                    $dbDir="{$targetDir}/{$curDb}";
                    if(!$this->isDir($dbDir)) {
                        mkdir($dbDir);
                    }
                    $curFile=fopen("{$dbDir}/{$curDb}.sql", "w");
                    fwrite($curFile, $header.$dbBuffer);
                    $writtenDbs++;
                    $mode="table";
                }
                continue;
            }
            if(preg_match('/^-- (?:Table structure|Final view structure) for (?:table|view) `(.+)`/', $line, $m)) {
                if($curFile) {
                    fclose($curFile);
                }
                $curFile=fopen("{$targetDir}/{$curDb}/{$m[1]}.struct.sql", "w");
                fwrite($curFile, "--\n{$line}--\n\n");
                $mode="table";
                continue;
            }
            if(preg_match('/^-- Dumping data for table `(.+)`/', $line, $m)) {
                if($curFile) {
                    fclose($curFile);
                }
                $curFile=fopen("{$targetDir}/{$curDb}/{$m[1]}.data.sql", "w");
                fwrite($curFile, "--\n{$line}--\n\n");
                $mode="table";
                continue;
            }
            if(preg_match('/^-- Temporary table structure for view /', $line)) {
                if($curFile) {
                    fclose($curFile);
                    $curFile=null;
                }
                $mode="skip";
                continue;
            }
            if($mode==="header") {
                $header.=$line;
                continue;
            }
            if($mode==="skip") {
                continue;
            }
            if($curFile) {
                fwrite($curFile, $line);
            }
        }
        if($curFile) {
            fclose($curFile);
        }
        fclose($handle);
        if(!$writtenDbs) {
            $this->pushLog("В файле дампа не найдено ни одной базы данных","red");
            return false;
        }
        return true;
    }
```

Логика: заголовок дампа (всё до первой секции `Current Database`) копим в `$header` и препендим в каждый `{db}.sql`. Между `-- Current Database` и `USE` буферизуем `CREATE DATABASE` и пишем в `{db}/{db}.sql`. Секции `Table structure`/`Final view structure` → `{table}.struct.sql`, `Dumping data` → `{table}.data.sql`, `Temporary table structure for view` (placeholder view) — пропускаем. Известная косметика: строки-разделители `--` и пустые строки перед секцией попадают в конец предыдущего файла — на корректность SQL не влияет.

- [ ] **Step 2: Запуск теста — должен пройти**

Run: `php -l control.php && php /tmp/test_mysql_split.php`
Expected: все строки `OK: ...`, финальное `Все проверки пройдены`

- [ ] **Step 3: Commit (только с подтверждения пользователя)**

```bash
git add control.php
git commit -m "feat: разбор mysqldump-дампа на файлы структуры и данных (splitMysqlDumpToFiles)"
```

---

### Task 3: Метод mysqlBackupAsQuery — сам дамп

**Files:**
- Modify: `control.php` — класс `DockerUpriverServerBackup`, добавить метод после `splitMysqlDumpToFiles()`

**Interfaces:**
- Consumes: `splitMysqlDumpToFiles(string $dumpFile, string $targetDir): bool` из Task 2; `$this->isContainerRunning("db")`, `$this->getEnvData()["MYSQL_ROOT_PASSWORD"]`, `$this->mkdir()`, `$this->isDir()`, `$this->isFile()` из `DockerUpriverServerBase`; `$res->getArrRet()`, `$res->isOk()`, `$res->getArrRetAsString()` из `DockerUpriverServerShellResult`.
- Produces: `public function mysqlBackupAsQuery(): bool` — вызывается из диспетчера в Task 4.

- [ ] **Step 1: Реализация метода**

```php
    public function mysqlBackupAsQuery(): bool
    {
        $targetDir="data/backup/db/mysql_as_query";
        $dumpFile="{$targetDir}/_dump.sql";
        $logFile="last_mysql_as_query_backup.log";
        $env=$this->getEnvData();

        if(!$this->isContainerRunning("db")) {
            $this->pushLog("Контейнер db не запущен","red");
            return false;
        }

        if(!$this->isDir($targetDir)) {
            $this->mkdir([$targetDir]);
            $this->shellExec("chown 1001:1001 {$targetDir}", false);
        }
        $this->shellExec("rm -rf {$targetDir}/*", false);

        $res=$this->shellExec("docker compose exec -T db mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} -N -e \"SHOW DATABASES;\"", false, true);
        if(!$res->isOk()) {
            $this->pushLog("Не удалось получить список баз данных","red");
            return false;
        }
        $skip=["information_schema","performance_schema","mysql","sys"];
        $dbs=[];
        foreach($res->getArrRet() as $dbName) {
            $dbName=trim($dbName);
            if($dbName!=="" && !in_array($dbName, $skip)) {
                $dbs[]=escapeshellarg($dbName);
            }
        }
        if(empty($dbs)) {
            $this->pushLog("Не найдено баз данных для резервного копирования","red");
            return false;
        }
        $dbList=implode(" ", $dbs);

        $this->pushLog("Запускаю резервное копирование mysql через mysqldump. Лог тут: {$logFile}");
        $res=$this->shellExec("docker compose exec -T db mysqldump --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} --single-transaction --databases {$dbList} 1> {$dumpFile} 2> {$logFile}", false);
        if(!$res->isOk() || !$this->isFile($dumpFile) || !filesize($dumpFile)) {
            if($this->isFile($logFile)) {
                $this->pushLog(file_get_contents($logFile));
            }
            $this->pushLog("Резервное копирование mysql (mysqldump) завершилось с ошибкой","red");
            $this->shellExec("rm -rf {$targetDir}/*", false);
            return false;
        }

        $this->pushLog("Разбиваю дамп на файлы структуры и данных");
        $ret=$this->splitMysqlDumpToFiles($dumpFile, $targetDir);
        if(!$ret) {
            $this->pushLog("Разбор дампа завершился с ошибкой","red");
            $this->shellExec("rm -rf {$targetDir}/*", false);
            return false;
        }
        unlink($dumpFile);
        $this->pushLog("Резервное копирование mysql (mysqldump) успешно завершено. Файлы в {$targetDir}","green");
        return true;
    }
```

Замечания:
- `1>`/`2>` действуют на хосте: stdout контейнера пишется в `$dumpFile` в корне репозитория-относительном пути, stderr — в лог.
- Имена БД приходят из самого MySQL, но всё равно экранируем `escapeshellarg` (AGENTS.md предупреждает про интерполяцию в shell).
- `!filesize($dumpFile)` — защита от пустого дампа (mysqldump может отдать 0 байт при ошибке соединения даже с нулевым кодом через exec).

- [ ] **Step 2: Проверка синтаксиса**

Run: `php -l control.php`
Expected: `No syntax errors detected`

- [ ] **Step 3: Регрессия теста парсера**

Run: `php /tmp/test_mysql_split.php`
Expected: `Все проверки пройдены` (новый метод не должен был задеть парсер)

- [ ] **Step 4: Commit (только с подтверждения пользователя)**

```bash
git add control.php
git commit -m "feat: бекап mysql через mysqldump --single-transaction (mysqlBackupAsQuery)"
```

---

### Task 4: Подкоманда `backup mysql_as_query`, help, AGENTS.md

**Files:**
- Modify: `control.php` — диспетчер `DockerUpriverServerBackup::run()`, после `break;` кейса `"backup"` (строка ~2182)
- Modify: `control.php` — `DockerUpriverServer::run()` (help), после строки 1211 (`backup backup`)
- Modify: `AGENTS.md` — блок команд бекапа

**Interfaces:**
- Consumes: `mysqlBackupAsQuery(): bool` из Task 3.
- Produces: команда `./control.php backup mysql_as_query`.

- [ ] **Step 1: Кейс в диспетчере**

После `break;` кейса `case "backup":` в `DockerUpriverServerBackup::run()` добавить:

```php
                case "mysql_as_query":
                    $ret=$this->mysqlBackupAsQuery();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование mysql (mysqldump) завершилось с ошибкой");
                    }
                    break;
```

- [ ] **Step 2: Строка в help**

После строки `$this->pushLog($this->addDelimiter("backup backup",  "сделать бекап"));` добавить:

```php
        $this->pushLog($this->addDelimiter("backup mysql_as_query",  "бекап mysql через mysqldump с разбиением на файлы (data/backup/db/mysql_as_query)"));
```

- [ ] **Step 3: Строка в AGENTS.md**

В блоке команд после `./control.php backup backup` добавить:

```
./control.php backup mysql_as_query            # бекап mysql через mysqldump в data/backup/db/mysql_as_query
```

- [ ] **Step 4: Проверка**

Run: `php -l control.php && php control.php help | grep mysql_as_query`
Expected: строка `backup mysql_as_query ... бекап mysql через mysqldump ...` в выводе help

- [ ] **Step 5: Commit (только с подтверждения пользователя)**

```bash
git add control.php AGENTS.md
git commit -m "feat: команда backup mysql_as_query (help, диспетчер, AGENTS.md)"
```

---

### Task 5: Финальная ручная проверка на сервере (выполняет пользователь)

На машине разработки команду не запускаем (AGENTS.md: команды меняют систему, нужен docker и sudo). После деплоя на сервер:

- [ ] **Step 1:** `./control.php backup mysql_as_query` — должен появиться зелёный лог об успехе
- [ ] **Step 2:** Проверить структуру: `ls data/backup/db/mysql_as_query/*/`, наличие `{db}.sql`, `*.struct.sql`, `*.data.sql`; сырого `_dump.sql` нет
- [ ] **Step 3:** Проверить восстановление таблицы вручную: `mysql testdb < data/backup/db/mysql_as_query/<db>/<table>.struct.sql` на тестовой базе (опционально)
- [ ] **Step 4:** Удалить временные файлы теста на машине разработки: `rm -f /tmp/upriver_test_dump.sql /tmp/test_mysql_split.php && rm -rf /tmp/upriver_mysql_as_query`
