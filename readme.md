# Начало
Скрип тестировался на `Debian 12`. Должен работать на любом debian-like дистрибутиве с версиями пакетов не ниже тех, что в `debian 12`.  

Выполняем от root
```shell
# создаем юзера
adduser vallefor 

# добавляем его в sudo группу
usermod -a -G sudo vallefor 
```
Логинимся под созданным пользователем
## Зависимости
```shell
sudo apt install sudo curl php-cli php-mbstring php-curl fuse3 mariadb-client ncdu htop git
```
> Важно ставить именно `php-cli`, а не метапакет `php`, чтобы apt не подтянул `apache2` и не занял 80-й порт.

## zsh
По желанию. Можно не ставить.
```shell
sudo apt install zsh
sh -c "$(curl -fsSL https://raw.githubusercontent.com/ohmyzsh/ohmyzsh/master/tools/install.sh)"
```

# Подготовка
Выполнить скрипт подготовки контейнеров
```shell
git clone https://github.com/Vallefor/upriver-server.git
cd upriver-server
./control.php prepare
```
Полный хелп показывается по команде
```shell
./control.php help
```

# Пример использования
Как правило при первом развертывании нам нужно собрать контейнеры, получить сертификаты и настроить бекапы
### Подготовка и запуск
```shell
# подготавливаем (процесс может занять минут 20-40)
./control.php prepare

# запускаем
./control.php up 
```
### Создание mysql базы 
```shell
# создаем базу данных
./control.php db db add host1

# создаем юзера для базы данных 
./control.php db user add host1_user host1 
```
### Создание виртуального хоста для nginx и получение сертификата
```shell
# создаем виртуальный хост, по http уже будет работать
mkdir data/vhosts/host1.example.com

# подготавливаем конфиг setup_cloudflare (по желанию)
./control.php certbot setup_cloudflare

# Получаем ssl сертификаты через cloudflare плагин 
./control.php certbot add_cloudflare host1.example.com www.host1.example.com

# Получаем ssl сертификаты без cloudflare плагина
./control.php certbot add host1.example.com www.host1.example.com 
```

### Настраиваем резервное копирование
```shell
# Добавляем удаленное хранилище
# Пока поддерживается только yandex cloud
./control.php backup add_destination

# Делаем первый бекап и смотрим, чтоб не было ошибок
./control.php backup backup 
```
После первого бекапа - создается файл `disaster_restore.php` - он будет необходим для восстановления бекапа, если умер жесткий диск (либо вы просто переезжаете на другой сервер)

### Работа с резервными копиями
Для резервного копирования используется [Hashbackup](https://hashbackup.com/).
```shell
# отображение списка версий
./control.php backup versions
```
