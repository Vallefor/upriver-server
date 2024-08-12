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
```
apt install zsh
sh -c "$(curl -fsSL https://raw.githubusercontent.com/ohmyzsh/ohmyzsh/master/tools/install.sh)"
```

# Подготовка
Выполнить скрипт подготовки контейнеров
```
git clone git@github.com:Vallefor/upriver-server.git
cd upriver-server
./control.php prepare
```
# Прочее
Полный хелп показывается по команде
```
./control.php help
```
# Примеры
##