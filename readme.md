# Начало
```
adduser vallefor # создаем юзера
usermod -a -G sudo vallefor # добавляем его в sudo группу
```
## Зависимости
```
apt install sudo curl php php-mbstring php-curl fuse mariadb-client ncdu htop git
```
## zsh
По желанию. Можно не ставить.
```shell
apt install zsh
sh -c "$(curl -fsSL https://raw.githubusercontent.com/ohmyzsh/ohmyzsh/master/tools/install.sh)"
```

# Подготовка
Выполнить скрипт подготовки контейнеров
```shell
git clone git@github.com:Vallefor/upriver-server.git
cd upriver-server
./control.php prepare
```
# Прочее
Полный хелп показывается по команде
```shell
./control.php help
```
# Примеры
Как правило при первом развертывании нам нужно собрать контейнеры, получить сертификаты и настроить бекапы
### Подготовка и запуск
```shell
./control.php prepare # подготавливаем
./control.php up # запускаем
```
### Создание mysql базы 
```shell
./controll.php db db add host1 # создаем базу данных
./controll.php db user add host1_user host1 # создаем юзера для базы данных
```
### Создание виртуального хоста для nginx и получение сертификата
```shell
mkdir data/vhosts/host1.example.com
./control.php certbot setup_cloudflare # подготавливаем конфиг setup_cloudflare (по желанию)
./control.php certbot add_cloudflare host1.example.com www.host1.example.com # Получаем ssl сертификаты через cloudflare плагин
./control.php certbot add host1.example.com www.host1.example.com # Получаем ssl сертификаты без cloudflare плагина
```