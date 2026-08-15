# Directory destination для backup — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Добавить в `./control.php backup add_destination` тип хранилища «directory» (hashbackup `type dir`), чтобы бекап можно было копировать в локальную директорию и тестировать цепочку восстановления.

**Architecture:** Один новый метод `initDirectory()` в классе `DockerUpriverServerBackup` (control.php), по образцу `initYandex()`: интерактивно спрашивает имя и путь, формирует блок `dest.conf` и отдаёт его в существующий `addDestination()`. В диспетчер `add_destination` добавляется пункт меню `4 - directory`.

**Tech Stack:** PHP 8 CLI, HashBackup (`dest.conf`, тип `dir`).

## Global Constraints

- Спека: `docs/superpowers/specs/2026-08-15-backup-directory-destination-design.md`.
- Тестов в проекте нет — проверка: `php -l control.php` + ручной прогон.
- Код-стиль control.php: компактный (без пробелов вокруг `=`, `.`), логи и комментарии на русском.
- Никаких проверок/создания директории — только запись в `dest.conf`.
- Все правки только в `control.php`, другие файлы не трогаем.

---

### Task 1: Метод initDirectory() и пункт меню

**Files:**
- Modify: `control.php` (~строка 1511, рядом с `initB2()`/`initSsh()`; ~строка 2530, диспетчер `add_destination`)

**Interfaces:**
- Consumes: `DockerUpriverServerBackup::addDestination(array $arr)`, `DockerUpriverServerBackup::isBlankError($str)`, `pushLog()` — уже существуют.
- Produces: `DockerUpriverServerBackup::initDirectory(): void` — вызывается из диспетчера `add_destination`.

- [ ] **Step 1: Добавить метод initDirectory()**

Вставить после `initSsh()` (control.php:~1518):

```php
    private function initDirectory()
    {
        $this->pushLog("Directory!");
        $this->pushLog("Введите название хранилища (любую строку)\n\r[по умолчанию: directory]");
        $name=readline("")?:"directory";

        $this->pushLog("Введите путь к директории (hb будет копировать в неё архивы):");
        $dir=readline("Директория:");
        $this->isBlankError($dir);

        $fullCfg=[
            "destname {$name}",
            "type dir",
            "dir {$dir}",
        ];

        $this->addDestination($fullCfg);
    }
```

- [ ] **Step 2: Добавить пункт меню в диспетчер**

В `case "add_destination"` (control.php:~2530) добавить строку меню и ветку:

```php
                    $this->pushLog("4 - directory");
```

и в `switch ($type)` после `case "3"`:

```php
                        case "4":
                            $this->initDirectory();
                            break;
```

- [ ] **Step 3: Проверить синтаксис**

Run: `php -l control.php`
Expected: `No syntax errors detected in control.php`

- [ ] **Step 4: Ручная проверка (на сервере, не на машине разработки)**

```
./control.php backup add_destination   # выбрать 4, ввести путь
cat data/hb_cache/dest.conf            # блок destname/type dir/dir дописан
./control.php backup backup            # hb копирует архивы в директорию
./control.php backup versions          # цепочка восстановления видит версии
```

Примечание: команды меняют систему и требуют sudo — выполняются пользователем вручную, не агентом.
