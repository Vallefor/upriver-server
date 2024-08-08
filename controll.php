#!/usr/bin/env php
<?php
ini_set("display_errors", 1);
class DockerUpriverServerShellResult
{
    protected $arrRet=[];
    protected string $cmd="";
    protected int|null $exitCode=null;

    static function create(string $cmd): static
    {
        $me = new static();
        return $me->setCmd($cmd);
    }
    public function isRetContents(string $needle): array
    {
        $impl=$this->getArrRetAsString();
        return strpos($impl, $needle)!==false;
    }
    public function getLastLine(): ?string
    {
        if(!empty($this->arrRet)) {
            return trim($this->arrRet[count($this->arrRet)-1]);
        }
        return null;
    }
    public function getArrRetAsString($glue=PHP_EOL): string
    {
        return trim(implode($glue, $this->arrRet));
    }
    public function getArrRet(): array
    {
        return $this->arrRet;
    }

    public function pushArrRet(string $arrRet): static
    {
        $this->arrRet[]=$arrRet;
        $ex = array_values(array_filter(explode(PHP_EOL, $arrRet)));

        foreach ($ex as $e) {
            $this->arrRet[] = $e;
        }

        return $this;
    }
    public function setArrRet(array $arrRet): static
    {
        $this->arrRet = $arrRet;
        return $this;
    }

    public function isOk(): bool
    {
        return $this->getExitCode() === 0;
    }
    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    public function setExitCode(?int $exitCode): static
    {
        $this->exitCode = $exitCode;
        return $this;
    }

    public function getCmd(): string
    {
        return $this->cmd;
    }

    public function setCmd(string $cmd): static
    {
        $this->cmd = $cmd;
        return $this;
    }

}
class DockerUpriverServerBase
{
    protected $shellExitCode;
    protected $args=[];
    protected $userId=0;
    static function create(): static
    {
        return new static();
    }
    public function getRandomString($length = 40): string
    {
        $chars="qazwsxedcrfvtgbyhnujmikolp1234567890QAZWSXEDCRFVTGBYHNUJMIKLOP_";
        $str="";
        for($i=$length;$i>=0;$i--) {
            $str.=substr($chars, random_int(0,strlen($chars)-1), 1);
        }
        return $str;
    }
    protected function isContainerRunning(string $code): bool
    {
        $ret = $this->shellExec("docker compose ps --format json", false);
        $arr = $ret->getArrRet();
        foreach ($arr as $json) {
            $decoded = json_decode($json, true);
            if (!empty($decoded) && $decoded["Service"] === $code) {
                if ($decoded["State"] === "running") {
                    return true;
                }
            }
        }
        return false;
    }
    public function getEnvData(): array
    {
        $env = file_get_contents(".env");
        $ex = explode(PHP_EOL, $env);
        $iReturn=[];
        foreach ($ex as $e) {
            $varVal = explode("=", $e);
            if(!empty($varVal) && isset($varVal[1]) && isset($varVal[0])) {
                $iReturn[$varVal[0]]=$varVal[1];
            }
        }
        return $iReturn;
    }
    public function getArgs(): array
    {
        return $this->args;
    }
    public function pushLog(string $str, $color=false): void
    {
        $colors=[
            "red"=>"\033[0;31m",
            "green"=>"\033[0;32m",
        ];
        $endColor="\033[0m";
        $str = $str!==" "?trim($str):$str;

        if(!empty($colors) && !empty($colors[$color])) {
            echo $colors[$color].$str.$endColor.PHP_EOL;
        } else {
            echo $str.PHP_EOL;
        }
    }
    public function setArgs(array $args): static
    {
        $this->args=$args;
        return $this;
    }
    public function isFile($path)
    {
        return is_file($path);
    }
    public function isDir($path)
    {
        return is_dir($path);
    }
    public function shellExec(string $cmd, $printProcess=true, $printToTempFile=false): DockerUpriverServerShellResult
    {
        $descriptorspec = array(
            0 => array("pipe", "r"),  // stdin - канал, из которого дочерний процесс будет читать
            1 => array("pipe", "w"),  // stdout - канал, в который дочерний процесс будет записывать
            2 => array("pipe", "w", "a") // stderr - файл для записи
        );
        $cwd = pathinfo(__FILE__, PATHINFO_DIRNAME);
        $env = [
            "SOME_ENV_VAR" => 1
        ];
        $pipes = [];
        $tmpLog=uniqid("tmp").".log";
        if($printToTempFile) {
            $cmd="{$cmd} 1> {$tmpLog} 2> {$tmpLog}";
        }
//        $this->pushLog("CMD_DEBUG: {$cmd}");
        $process = proc_open($cmd, $descriptorspec, $pipes, $cwd, $env);
        $returnArr=[];
        $exitCode=null;
        $execResult=DockerUpriverServerShellResult::create($cmd);
        while ($stdout = fread($pipes[1], 10*1024)) {
//            print_r(proc_get_status($process));
            if($printProcess) {
                $this->pushLog($stdout);
            }
            $execResult->pushArrRet($stdout);
        }

        $lastStatus = proc_get_status($process);
        if($lastStatus["running"] === false) {
            $execResult->setExitCode($lastStatus["exitcode"]);
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if($printToTempFile) {
            $logCont = file_get_contents($tmpLog);
            unlink($tmpLog);
            $execResult->setArrRet(explode(PHP_EOL, $logCont));
        }

        return $execResult;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function setUserId(int $userId): static
    {
        $this->userId = $userId;
        return $this;
    }
}
class DockerUpriverServerPreparer extends DockerUpriverServerBase
{
    public function mkdir(array|string $dirsArr, $perm=0755, $chown=null)
    {
        if(!is_array($dirsArr)) {
            $dirsArr=[$dirsArr];
        }
        foreach ($dirsArr as $dir) {
            if(!is_dir($dir)) {
                mkdir($dir, $perm, true);
            } else {
                chmod($dir, $perm);
            }
            if($chown) {
                $this->shellExec("chown {$chown} {$dir}");
            }
        }
    }
    public function prepareEnv()
    {
        if(!$this->isFile(".env")) {
            $this->pushLog("Создаю .env файл", "green");
            $strtr=[
                "db_password"=>$this->getRandomString(),
                "redis_password"=>$this->getRandomString(),
                "backup_key"=>"backuppass",
                "rabbit_user"=>"upriver_server",
                "user_uid"=>$this->getUserId(),
                "rabbit_password"=>$this->getRandomString(),
                "mongo_user"=>"root",
                "mongo_password"=>$this->getRandomString(),
            ];
            $cur=file_get_contents("conf_for_copy/.env");
            $new = strtr($cur,$strtr);
            file_put_contents(".env", $new);
//            chown(".env","root");
            chmod(".env",0700);

        } else {
            $this->pushLog("Файл .env уже был создан. Пропуск.", "green");
        }
        return true;
    }
    public function installDocker()
    {
        $res = $this->shellExec("command -v docker", false);
        if($res->getLastLine()) {
            $this->pushLog("docker уже установлен","green");
            $success=true;
        } else {
            $this->pushLog("Устанавливаю docker","green");
            $ret=$this->shellExec("curl -sSL https://get.docker.com/ | sh", false);
            if(!$ret->isOk()) {
                $success=false;
            } else {
                $success=true;
            }
        }
        if(!$this->isFile("/usr/local/lib/docker/cli-plugins/docker-compose")) {
            $this->pushLog("Устанавливаю docker compose plugin", "green");
            $this->mkdir("/usr/local/lib/docker/cli-plugins");
            $res = $this->shellExec("curl -SL https://github.com/docker/compose/releases/download/v2.29.1/docker-compose-linux-x86_64 -o /usr/local/lib/docker/cli-plugins/docker-compose");
            if (!$res->isOk()) {
                $success = false;
            } else {
                $this->shellExec("chmod +x /usr/local/lib/docker/cli-plugins/docker-compose");
            }
        } else {
            $this->pushLog("docker compose plugin уже установлен", "green");
        }


        if($success) {
            $this->pushLog("Включаю docker сервис и добавляю в автозапуск","green");
            if($this->shellExec("systemctl enable docker")->isOk()) {
                if($this->shellExec("systemctl start docker")->isOk()) {

                } else {
                    $this->pushLog("Не получилось запустить docker","red");
                }
            } else {
                $this->pushLog("Не получилось включить docker в автозагрузку","red");
            }
            $this->shellExec("systemctl start docker");
            return true;
        }
        return false;
    }
    public function pullContainer($code): bool
    {
        $this->pushLog("Получаю контейнер {$code}");
        $result = $this->shellExec("docker compose pull {$code}", false, true);
        if(!$result->isOk()) {
//            echo $result->getArrRetAsString();
            $this->pushLog($result->getArrRetAsString());
            $this->pushLog("Не получилось получить контейнер {$code}" , "red");
            return false;
        }
        return true;
    }
    protected function prepareConfigs($code)
    {
        switch ($code) {
            case "elastic":
                if(!$this->isFile("data/elasticsearch/stemmer_override.txt")) {
                    $this->pushLog("Создаю файл stemmer_override.txt для {$code}");
                    file_put_contents("data/elasticsearch/stemmer_override.txt", "то => то");
                }
                if(!$this->isFile("data/elasticsearch/synonyms.txt")) {
                    $this->pushLog("Создаю файл synonyms.txt для {$code}");
                    file_put_contents("data/elasticsearch/synonyms.txt", "контакты, контактная информация");
                }
                break;
            case "mongo":
                $this->pushLog("Подготавливаю конфиг для {$code}");
                $this->shellExec("docker compose up -d --no-deps mongo");
                sleep(3);
                $res=$this->shellExec('sudo docker compose exec mongo mongosh --eval "rs.status()"', false);
                if(!$res->isOk()) {
                    $log="{$code}.log";
                    $res=$this->shellExec('sudo docker compose exec mongo mongosh --eval "rs.initiate({_id: \"upriver\",version: 1,members: [{ _id: 0, host : \"mongo:27017\" }]})" 1> '.$log." 2> {$log}");
                    if($res->isOk()) {
                        $this->pushLog("Реплика инициирована для {$code}","green");
                    }
                } else {
                    $this->pushLog("Реплика уже была инициирована для {$code}","green");
                }
                $this->shellExec("docker compose down");
                break;
            case "haproxy":
                if(!$this->isFile("data/haproxy/haproxy.cfg")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");
                    copy("conf_for_copy/haproxy.cfg", "data/haproxy/haproxy.cfg");
                }
                break;
            case "nginx":
                if(!$this->isFile("data/nginx/conf/dhparam.pem")) {
                    $this->pushLog("Генерирую dhparam.pem");
                    $ret=$this->shellExec("openssl dhparam -out data/nginx/conf/dhparam.pem 2048", false);
                    if(!$ret->isOk()) {
                        $this->pushLog("Ошибка генерации dhparam.pem Команда завершилась ошибкой: ".$ret->getCmd(),"red");
                        die();
                    }
                }
                if(!$this->isFile("data/nginx/conf/nginx.key")) {
                    $this->pushLog("Генерирую nginx.key и nginx.crt");
                    $ret = $this->shellExec('openssl req -x509 -nodes -days 3650 -subj "/C=RU/ST=Moscow/L=Moscow/O=Upriver/OU=IT/CN=notexist.site/emailAddress=dmitry@upriver.ru" -newkey rsa:2048 -keyout data/nginx/conf/nginx.key -out data/nginx/conf/nginx.crt', false);
                    if(!$ret->isOk()) {
                        $this->pushLog("Ошибка генерации nginx.key и nginx.crt. Команда завершилась ошибкой: ".$ret->getCmd(),"red");
                        die();
                    }
                }
                if(!$this->isFile("data/nginx/nginx.conf")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");
                    $readDir = "conf_for_copy/nginx";
                    $directory = new \RecursiveDirectoryIterator($readDir);
                    $iterator = new \RecursiveIteratorIterator($directory);
                    foreach ($iterator as $fileinfo) {
                        /** @var SplFileInfo $fileinfo */
                        if ($fileinfo->isFile()) {
                            $file = $fileinfo->getPath() . "/" . $fileinfo->getFilename();
                            $newFile = str_replace("conf_for_copy", "data", $file);
                            if (!$this->isFile($newFile)) {
                                copy($file, $newFile);
                            }
                        }
                    }
                }
                break;
            case "php8":
                if(!$this->isFile("data/php/php8/php.ini")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");
                    $iniConf = file_get_contents("conf_for_copy/php.ini");
                    $env = $this->getEnvData();
                    $iniConf = str_replace("redis_password", $env["REDIS_PASSWORD"], $iniConf);
                    file_put_contents("data/php/php8/php.ini", $iniConf);
                }
                if(!$this->isFile("data/php/php8/pools/www_pool.conf")) {
                    $poolConf = file_get_contents("conf_for_copy/www_pool.conf");
                    file_put_contents("data/php/php8/pools/www_pool.conf", $poolConf);
                }
                if(!$this->isFile("data/php/php8/crontabs/phpuser")) {
                    $env=$this->getEnvData();
                    touch("data/php/php8/crontabs/phpuser");
                    $this->shellExec("chown {$env["PHP_USER"]}:systemd-timesync data/php/php8/crontabs/phpuser");
                }
                break;
            case "db":
                if(!$this->isFile("data/mysql/my.cnf.d/mysql.conf")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");
                    $mysqlConf = file_get_contents("conf_for_copy/mysql.conf");
                    file_put_contents("data/mysql/my.cnf.d/mysql.conf", $mysqlConf);
                    $this->shellExec("chown 1001:1001 data/mysql/my.cnf.d/mysql.conf");
                }
                break;
            case "redis":
                if(!$this->isFile("data/redis/conf/redis.conf")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");

                    $redisConf = file_get_contents("conf_for_copy/redis.conf");
                    $env = $this->getEnvData();
                    $redisConf = str_replace("redis_password", $env["REDIS_PASSWORD"], $redisConf);
                    file_put_contents("data/redis/conf/redis.conf", $redisConf);
                }
                break;
        }
    }
    protected function prepareDirs($code)
    {
        $env = $this->getEnvData();

        $list=[
            "elastic"=>[
                "chown"=>"{$env["PHP_USER"]}:root",
                "dirs"=>[
                    "data/elasticsearch",
                ]
            ],
            "mongo"=>[
                "chown"=>"root:root",
                "dirs"=>[
                    "data/mongo/configdb",
                    "data/mongo/db",
                    "data/backup/db/mongo"
                ]
            ],
            "rabbitmq"=>[
                "chown"=>"999:999",
                "dirs"=>[
                    "data/rabbitmq"
                ]
            ],
            "haproxy"=>[
                "chown"=>"root:root",
                "dirs"=>[
                    "data/haproxy"
                ]
            ],
            "nginx"=>[
                [
                    "chown"=>"root:root",
                    "dirs"=>[
                        "data/nginx/conf.d",
                        "data/nginx/conf",
                    ]
                ],
                [
                    "chown"=>"{$env["PHP_USER"]}:{$env["PHP_GROUP"]}",
                    "dirs"=>[
                        "data/vhosts",
                    ]
                ],
            ],
            "certbot"=>[
                "chown"=>"root:root",
                "dirs"=>[
                    "data/certbot"
                ]
            ],
            "php8"=>[
                [
                    "chown"=>"{$env["PHP_USER"]}:{$env["PHP_GROUP"]}",
                    "dirs"=>[
                        "data/php/php8",
                        "data/php/php8/pools",
                        "data/php/.ssh",
                    ]
                ],
                [
                    "chown"=>"{$env["PHP_USER"]}:systemd-timesync",
                    "chmod"=>"",
                    "dirs"=>[
                        "data/php/php8/crontabs",
                    ]
                ]
            ],
            "redis"=>[
                "chown"=>"root:root",
                "dirs"=>[
                    "data/redis",
                    "data/redis/conf",
                ]
            ],
            "db"=>[
                "chown"=>"1001:1001",
                "dirs"=>[
                    "data/mysql",
                    "data/mysql/data",
                    "data/mysql/log",
                    "data/mysql/my.cnf.d",
                    "data/backup/db/mysql",
                ]
            ]
        ];

        if(!empty($list[$code])) {
            $iter=[];
            if(is_array($list[$code]) && !isset($list[$code][0])) {
                $iter=[$list[$code]];
            } else {
                $iter=$list[$code];
            }
            $this->pushLog("Подготавливаю директории к контейнеру {$code}","green");
            foreach ($iter as $listPart) {
                $this->mkdir($listPart["dirs"], 0755, $listPart["chown"]);
            }
        }
    }
    private function buildContainer($code)
    {
        $log="build_{$code}.log";
        $this->pushLog("Начинаю сборку {$code}. Лог файл: {$log}");
        $ret=$this->shellExec("docker compose build {$code} 1> {$log} 2> {$log}");
        if($ret->isOk()) {
            $this->pushLog("Контейнер {$code} собран", "green");
            unlink($log);
            return true;
        } else {
            $this->pushLog("Ошибка сборки контейнера {$code}", "red");
            $this->shellExec("tail -n 20 {$log}");
            return false;
        }
    }
    private function checkContainer($code)
    {
        $this->pushLog("Пробую запустить контейнер {$code}");
        $ret=$this->shellExec("docker compose up -d {$code}");
        if($ret->isOk()) {
            sleep(3);
            $ret=$this->shellExec("docker compose ps --format json", false);
            $arr=$ret->getArrRet();
            foreach ($arr as $json) {
                $decoded=json_decode($json, true);
                if(!empty($decoded) && $decoded["Service"] === $code) {
                    if($decoded["State"] === "running") {
                        $this->pushLog("С контейнером [{$code}] все в порядке","green");
                        $this->shellExec("docker compose down");
                        return true;
                    }
                }
            }
        }
        $this->shellExec("docker compose stop {$code}");
        return false;
    }
    public function run()
    {
        $ret = $this->prepareEnv();
        if($ret) {
            $ret=$this->installDocker();
        }
        if($ret) {
            $containersList=[
                "mongo",
                "nginx",
                "haproxy",
                "dbbackup",
                "db",
                "memcached",
                "redis",
                "rabbitmq",
            ];
            $ret=true;
            foreach($containersList as $container) {
                if(!$this->pullContainer($container)) {
                    $ret=false;
                    break;
                } else {
                    $this->prepareDirs($container);
                    $this->prepareConfigs($container);
                }
            }
            if($ret) {
                $containersToBuild = [
                    "php8",
                    "php8_backup",
                    "certbot",
                    "elastic"
                ];
                foreach ($containersToBuild as $container) {
                    if (!$this->buildContainer($container)) {
                        $ret = false;
                        break;
                    } else {
                        $this->prepareDirs($container);
                        $this->prepareConfigs($container);
                    }
                }
            }

            if($ret) {
                $needToCheck = [
                    "db",
                    "memcached",
                    "redis",
                    "rabbitmq",
                    "mongo",
                    "elastic",
                    "certbot",
                    "php8",
                    "haproxy",
                    "nginx"
                ];
                foreach ($needToCheck as $container) {
                    if (!$this->checkContainer($container)) {
                        $ret=false;
                        $this->pushLog("Не удалось запустить контейнер {$container}. Выполните команду вручную: sudo docker compose up --no-deps {$container}", "red");
                    }
                }
            }


        }
        if(!$ret) {
            $this->pushLog("Ошибка. Продолжение невозможно.","red");
        } else {
            $this->pushLog("Успех! Все операции успешно завершены","green");
        }
//        print_r($this->shellExec("cat only_root.txt"));
    }
}

class DockerUpriverServer extends DockerUpriverServerBase
{
    static function create(): static
    {
        return new static();
    }

    public function run(): void
    {
        $res = $this->shellExec('id -u', false);
        $uid = $res->getLastLine();
        if($uid != 0) {
            $this->pushLog("ID текущего пользователя: {$uid}. Привет!", "green");
        }
        if($uid != 0) {
            $this->shellExec("sudo ./controll.php {$uid} ".implode(" ", $this->args));
            die();
        } else {
            $userId=array_shift($this->args);
            if(is_numeric($userId)) {
                $this->setUserId($userId);
            } else {
                $this->pushLog("Вы должны запустить скрипт от обычного пользователя", "red");
                die();
            }
        }


        $app=null;
        $checkArg=$this->args[0];
        if(preg_match("#^php.*#i", $checkArg)) {
            $checkArg = "php";
        }
        switch ($checkArg) {
            case "db":
                $app=DockerUpriverServerMysql::create();
                break;
            case "php":
                $app=DockerUpriverServerPhp::create();
                break;
            case "nginx":
                $app=DockerUpriverServerNginx::create();
                break;
            case "help":
                $app=DockerUpriverServerHelp::create();
                break;
            case "prepare":
                $app=DockerUpriverServerPreparer::create();
                break;
        }
        if($app) {
            $app->setArgs($this->getArgs())
                ->setUserId($this->getUserId())
                ->run();
        } else {
            $this->pushLog("Нечего делать");
        }
    }
}

class DockerUpriverServerHelp extends DockerUpriverServerBase {
    private function addDelimiter($str, $descr)
    {
        $num=60;
        $nowLen = mb_strlen($str);
        return $str.str_repeat(" ", $num-$nowLen).$descr;
    }
    public function run()
    {
        $tabs="\t";
        $this->pushLog("service","green");
        $this->pushLog($this->addDelimiter("service rebuild [name]","пересобрать сервис"));
        $this->pushLog($this->addDelimiter("service restart [name]", "перезапустить сервис с --force-recreate"));
        $this->pushLog("-");
        $this->pushLog("nginx","green");
        $this->pushLog($this->addDelimiter("nginx reload", "перезгрузить конфиг nginx"));
        $this->pushLog($this->addDelimiter("nginx test", "протестировать конфиг nginx"));
        $this->pushLog("-");
        $this->pushLog("db","green");
        $this->pushLog($this->addDelimiter("db restart",  "перезапустить mysql"));
        $this->pushLog($this->addDelimiter("db console",  "открыть SQL консоль"));
        $this->pushLog($this->addDelimiter("db db add [name]", "создать базу данных"));
        $this->pushLog($this->addDelimiter("db user add [name] [db_name] [password?]","создать юзера и дать ему доступ к БД. Если пароль не установлен - он сгенерируется."));
        $this->pushLog("-");
        $this->pushLog("certbot","green");
        $this->pushLog($this->addDelimiter("certbot renew",  "обновить все сертификаты"));
        $this->pushLog($this->addDelimiter("certbot add [domain1] [domain2?] [domainN?]",  "получить сертификат на домены и создать сервер nginx"));
        $this->pushLog($this->addDelimiter("certbot add_cloudflare [domain1] [domain2?] [domainN?]",  "получить сертификат на домены используя cloudflare и создать сервер nginx"));
        $this->pushLog($this->addDelimiter("certbot setup_cloudflare",  "настроить cloudflare"));
        $this->pushLog("-");
        $this->pushLog("backup","green");
        $this->pushLog($this->addDelimiter("backup init",  "инициализировать бекап"));
        $this->pushLog($this->addDelimiter("backup versions",  "посмотреть версии бекапа"));
        $this->pushLog($this->addDelimiter("backup systemd install",  "добавить systemd сервис и таймер, для автоматического бекапа"));
        $this->pushLog($this->addDelimiter("backup backup",  "сделать бекап"));
        $this->pushLog($this->addDelimiter("backup snapshots",  "показать снэпшоты"));
        $this->pushLog($this->addDelimiter("backup restore all",  "восстановить все из бекапа"));
        $this->pushLog($this->addDelimiter("backup restore configs",  "восстановить конфиги из бекапа"));
        $this->pushLog($this->addDelimiter("backup restore db",  "восстановить базы данных из бекапа"));
        $this->pushLog("-");
        $this->pushLog("notify","green");
        $this->pushLog($this->addDelimiter("notify discord setup",  "настроить уведомления в discord"));
        $this->pushLog($this->addDelimiter("notify test",  "отправить тестовое уведомление"));

    }
}
class DockerUpriverServerNginx extends DockerUpriverServerBase {
    public function run()
    {
        array_shift($this->args);
        if(!empty($this->args[0])) {
            if(!$this->isContainerRunning("nginx")) {
                $this->pushLog("Контейнер не запущен","red");
            }
            switch ($this->args[0]) {
                case "reload":
                    $ret = $this->shellExec("docker compose exec nginx nginx -s reload", false, true);
                    if ($ret->isOk()) {
                        $this->pushLog("Конфигурация перезагружена", "green");
                    } else {
                        $this->pushLog($ret->getArrRetAsString());
                        $this->pushLog("Не удалось выполнить команду", "red");
                    }

                    break;
                case "test":
                    $ret = $this->shellExec("docker compose exec nginx nginx -t", false, true);
                    if ($ret->isOk()) {
                        $this->pushLog("Конфигурация в порядке", "green");
                    } else {
                        $this->pushLog($ret->getArrRetAsString());
                        $this->pushLog("Ошибка в конфигурации", "red");
                    }
                    break;
            }
        }
    }
}

class DockerUpriverServerPhp extends DockerUpriverServerBase {
    public function run()
    {
//        array_shift($this->args);
       if(!empty($this->args[0])) {
           if(!$this->isContainerRunning($this->args[0])) {
               $this->pushLog("Контейнер не запущен","red");
           }
           switch ($this->args[1]) {
               case "reload":
                   //docker-compose exec ${MODE} bash -c "killall -USR2 php-fpm
                   $ret = $this->shellExec("docker compose exec {$this->args[0]} bash -c \"killall -USR2 php-fpm\"", false, true);
                   if ($ret->isOk()) {
                       $this->pushLog("Конфигурация перезагружена", "green");
                   } else {
                       $this->pushLog($ret->getArrRetAsString());
                       $this->pushLog("Не удалось выполнить команду", "red");
                   }

                   break;
               case "restart":
                   /*
                    *     echo "disable server ${MODE}-back/${MODE}" | ncat 127.0.0.1 9900
                        docker-compose up -d --no-deps --force-recreate ${MODE}
                        echo "enable server ${MODE}-back/${MODE}" | ncat 127.0.0.1 9900
                        docker-compose up -d --no-deps --force-recreate ${MODE}_backup
                    */
                   $this->pushLog("haproxy: отправляю на профилактику {$this->args[0]}-back/{$this->args[0]}");
                   $this->shellExec("echo \"disable server {$this->args[0]}-back/{$this->args[0]}\" | ncat 127.0.0.1 9900", false);
                   $this->pushLog("Перезсоздаю и перезагружаю [{$this->args[0]}]");
                   $ret=$this->shellExec("docker compose up -d --no-deps --force-recreate {$this->args[0]}");
                   if($ret->isOk()) {
                       $this->pushLog("haproxy: вывожу из профилактики {$this->args[0]}-back/{$this->args[0]}");
                       $this->shellExec("echo \"enable server {$this->args[0]}-back/{$this->args[0]}\" | ncat 127.0.0.1 9900", false);
                       $this->pushLog("Перезсоздаю и перезагружаю [{$this->args[0]}_backup]");
                       $ret = $this->shellExec("docker compose up -d --no-deps --force-recreate {$this->args[0]}_backup");
                       if($ret->isOk()) {
                           $this->pushLog("Операция успешно выполнена", "green");
                       } else {
                           $this->pushLog("Не получилось перезагрузить [{$this->args[0]}_backup]. Команда: ".$ret->getCmd(), "red");
                       }
                   } else {

                   }
                   break;
           }
       }
    }
}

class DockerUpriverServerMysql extends DockerUpriverServerBase
{
    private function mysqlQuery($query)
    {
        $env=$this->getEnvData();
        $ret = $this->shellExec("docker compose exec db mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} -e \"{$query}\" ", false, true);
        if($ret->isOk()) {
            if(strpos($ret->getArrRetAsString(), "ERROR")!==false) {
                $ret->setExitCode(1);
            }
        }
        return $ret;
    }
    public function run()
    {
        if(count($this->args) <= 1) {
            $this->pushLog("Нечего делать");
            return;
        }
        if (!empty($this->args[0])) {
            if (!$this->isContainerRunning($this->args[0])) {
                $this->pushLog("Контейнер не запущен", "red");
            }
            switch ($this->args[1]) {
                case "user":
                    if(($this->args[2]??"") === "drop") {
                        if(!empty($this->args[3])) {
                            $userName = $this->args[3];
                            $res = $this->mysqlQuery("DROP USER '{$userName}'@'%'");
                            if($res->isOk()) {
                                $this->pushLog("Пользователь успешно удален","green");
                            } else {
                                $this->pushLog($res->getArrRetAsString());
                                $this->pushLog("Не получилось удалить пользователя.","red");
                            }
                        }
                    }
                    if(($this->args[2]??"") === "add") {
                        if(!empty($this->args[3])) {
                            $userName=$this->args[3];
                            $dataBase=$this->args[4] ?? false;
                            $password=$this->args[5] ?? $this->getRandomString();
                            if($userName && $dataBase) {
                                $res=$this->mysqlQuery("CREATE USER '{$userName}'@'%' IDENTIFIED WITH mysql_native_password BY '{$password}'");
                                if($res->isOk()) {
                                    $res = $this->mysqlQuery("GRANT SELECT, INSERT, UPDATE, REFERENCES, DELETE, CREATE, DROP, ALTER, INDEX, TRIGGER, CREATE VIEW, SHOW VIEW, EXECUTE, ALTER ROUTINE, CREATE ROUTINE, LOCK TABLES ON \`{$dataBase}\`.* TO '{$userName}'@'%'");
                                    if($res->isOk()) {
                                        $this->pushLog("Пользовател [{$userName}] создан с паролем: {$password}","green");
                                    } else {
                                        $this->pushLog("Не получилось выдать пользователю [{$userName}] права на базу [{$dataBase}].","red");
                                    }
                                } else {
                                    $this->pushLog($res->getArrRetAsString());
                                    $this->pushLog("Не получилось создать пользователя.","red");
                                }
                            }
                            if(!empty($this->args[4])) {
                                $dataBase=$this->args[4];
                                if(!empty($this->args[4])) {

                                }
                            }
                        }
                    }
                    //CREATE USER '$4'@'%' IDENTIFIED WITH mysql_native_password BY '${pass}'
                    break;
                case "db":
                    if($this->args[2]??"" === "add") {
                        if(!empty($this->args[3])) {
                            $this->pushLog("Создаю базу данных [{$this->args[3]}]");
                            $ret=$this->mysqlQuery("CREATE DATABASE \"{$this->args[3]}\" CHARACTER SET utf8mb4 COLLATE 'utf8mb4_general_ci'");
                            if(strpos($ret->getArrRetAsString(), "ERROR") !== false) {
                                $this->pushLog("Не удалось создать базу данных", "red");
                            } else {
                                $this->pushLog("Операция выполнена успешно", "green");
                            }
                        }
                    }
                break;
                case "console":
                    $env=$this->getEnvData();
                    $this->shellExec("docker compose exec --no-TTY {$this->args[0]} mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} -e \"SELECT USER();\" ");
//                    $this->pushLog("docker compose exec {$this->args[0]} mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]}");
//                    $ret=$this->shellExec("mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]}",true, true);
//                    echo "mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]}";
//                    $ret=$this->shellExec("ssh -T vallefor@test.upriver.ru", false, true);
//                    echo $ret->getArrRetAsString();
//                    echo $ret->getArrRetAsString();
//                    echo $handle;
//                    while($read = fread($handle, 10)) {
//                        echo $read;
//                    }
                    break;
                case "restart":
                    $this->pushLog("Перезапускаю db");
                    $res=$this->shellExec("docker compose restart {$this->args[0]}");
                    if($res->isOk()) {
                        sleep(3);
                        if($this->isContainerRunning($this->args[0])) {
                            $this->pushLog("Успех!", "green");
                        } else {
                            $this->pushLog("Команда выполнилось успешно, но похоже контейнер не запустился", "red");
                        }
                    } else {
                        $this->pushLog("Не получилось", "red");
                    }
                    break;
            }
        }
    }
}

array_shift($argv);
DockerUpriverServer::create()
    ->setArgs($argv)
    ->run();
