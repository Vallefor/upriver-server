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
# подготавливаем (процесс может занять минут 20-40)
./control.php prepare

# запускаем
./control.php up 
```
### Создание mysql базы 
```shell
# создаем базу данных
./controll.php db db add host1

# создаем юзера для базы данных 
./controll.php db user add host1_user host1 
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