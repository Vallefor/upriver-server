# Дизайн: destination типа «directory» для backup

Дата: 2026-08-15

## Цель

Добавить в команду `./control.php backup add_destination` новый тип хранилища — локальную директорию (hashbackup `type dir`). Это позволит прогнать полную цепочку «бекап → восстановление» без внешнего облака.

## Изменения в control.php

1. В диспетчере `add_destination` (control.php:~2530) добавить пункт меню `4 - directory`, вызывающий `initDirectory()`.
2. Новый метод `DockerUpriverServerBackup::initDirectory()`:
   - спрашивает имя хранилища (readline, по умолчанию `directory`);
   - спрашивает путь к директории, пустой ввод — ошибка через `isBlankError()`;
   - формирует конфиг и передаёт в существующий `addDestination()`:
     ```
     destname {name}
     type dir
     dir {path}
     ```
3. Никаких проверок и создания директории не делается — только запись в `dest.conf` (решение пользователя). Если пути не будет в момент бекапа, hb сам сообщит об ошибке.

## Что не меняется

- `addDestination()` — переиспользуется как есть (дописывает блок в `data/hb_cache/dest.conf`, права 0700).
- `disaster_restore.php` — копирует `dest.conf` целиком, работает автоматически.
- Код-стиль: компактный, комментарии и логи на русском.

## Проверка

- `php -l control.php` — синтаксис.
- Ручной прогон: `add_destination` → 4 → ввести путь → `backup backup` → `backup versions` / `restore`.
