#!/usr/bin/env php
<?php
ini_set("display_errors", 1);

class CurlResponse
{
    private array $responceArr=[];
    static function create(array $arr)
    {
        $me=new static();
        return $me->setResponseArr($arr);
    }
    public function getBodyAsString():string
    {
        return $this->responceArr["body"];
    }
    public function getBodyAsJson():array
    {
        return json_decode($this->responceArr["body"], true);
    }
    public function isOk()
    {
        $code=$this->responceArr["info"]["http_code"];
        if($code>=200 && $code < 300) {
            return true;
        }
        return false;
    }
    public function setResponseArr(array $arr): static
    {
        $this->responceArr=$arr;
        return $this;
    }

    public function getResponceArr(): array
    {
        return $this->responceArr;
    }
}
class CurlRequest
{
	private $curl;
	private $curlInfo;
	private $curlOpts=[];
	private $lastHeaders=[];
	private $lastCall=[];
	function setUrl($url)
	{
		$this->curlOpts[CURLOPT_URL]=$url;
		return $this;
	}
	function useCookies($cookieFile=false)
	{
		if(!$cookieFile) {
			$cookieFile=tempnam(sys_get_temp_dir(), "curlCookie");
		}
		$this->curlOpts[CURLOPT_COOKIESESSION]=true;
		$this->curlOpts[CURLOPT_COOKIEJAR]=$cookieFile;
		$this->curlOpts[CURLOPT_COOKIEFILE]=$cookieFile;
		return $this;

	}
	function addHeaders($headers)
	{
		if(!empty($this->curlOpts[CURLOPT_HTTPHEADER])) {
			$this->curlOpts[CURLOPT_HTTPHEADER]=array_merge($this->curlOpts[CURLOPT_HTTPHEADER], $headers);
		} else {
			$this->curlOpts[CURLOPT_HTTPHEADER]=$headers;
		}
		return $this;
	}
	function setHeaders($headers)
	{
		$this->curlOpts[CURLOPT_HTTPHEADER]=$headers;
		return $this;
	}
	function setBasicAuth($login,$pass)
	{
		$this->curlOpts[CURLOPT_USERPWD]="{$login}:{$pass}";
		return $this;
	}
	function setMethod($method)
	{
		$this->curlOpts[CURLOPT_CUSTOMREQUEST]=$method;
		if($method === "HEAD") {
			$this->curlOpts[CURLOPT_NOBODY]=true;
		}
		return $this;
	}
	function getMethod()
	{
		return $this->curlOpts[CURLOPT_CUSTOMREQUEST];
	}
	function setJsonBody(array $arr)
	{
		$json=json_encode($arr);
		$this->curlOpts[CURLOPT_POSTFIELDS]=$json;
		$this->addHeaders(["Content-Type: application/json"]);
		return $this;
	}
	function setBody($body)
	{
		if($body) {
			if(is_resource($body)) {
				$this->curlOpts[CURLOPT_INFILE] = $body;
				$this->curlOpts[CURLOPT_PUT] = true;
				$this->curlOpts[CURLOPT_UPLOAD] = true;
				$this->curlOpts[CURLOPT_INFILESIZE] = fstat($body)["size"];
			} else {
				$this->curlOpts[CURLOPT_POSTFIELDS] = $body;
			}
		}
		return $this;
	}
	function followLocation()
	{
		$this->curlOpts[CURLOPT_FOLLOWLOCATION] = true;
		return $this;
	}
	function getLastCallResult()
	{
		return $this->lastCall;
	}
	function getCurlOpts()
	{
		return $this->curlOpts;
	}
	private function getCurl()
	{
		$curl=curl_init();
		if(!isset($this->curlOpts[CURLOPT_RETURNTRANSFER])) {
			$this->curlOpts[CURLOPT_RETURNTRANSFER] = true;
		}
		if(!isset($this->curlOpts[CURLOPT_HEADER])) {
			$this->curlOpts[CURLOPT_HEADER] = true;
		}
//		print_r($this->curlOpts);
		curl_setopt_array($curl,$this->curlOpts);
		return $curl;
	}
	function parseHeader($header)
	{
		$parsed = array_map(function($x) {
			return array_map("trim", explode(":", $x, 2));
		}, array_filter(array_map("trim", explode("\n", $header))));
		$trulyParsed=[];
		foreach ($parsed as $val) {
			$trulyParsed[strtolower($val[0])]=!empty($val[1])?$val[1]:"";
		}
		return $trulyParsed;
	}
	function curlHeaderOut()
	{
		$this->curlOpts[CURLINFO_HEADER_OUT]=true;
		return $this;
	}
	function callResponse()
    {
        return CurlResponse::create($this->call());
    }
	function call()
	{
		if(!empty($this->curlOpts[CURLOPT_INFILE])) {
			if(is_resource($this->curlOpts[CURLOPT_INFILE])) {
				if(!$this->curlOpts[CURLOPT_INFILESIZE]) {
					if(stream_get_meta_data($this->curlOpts[CURLOPT_INFILE])["uri"]) {
						$headers=\Eva\CurlRequest::create()
							->setUrl(stream_get_meta_data($this->curlOpts[CURLOPT_INFILE])["uri"])
							->setMethod("GET")
							->callHeaders();
						$size=0;
						foreach ($headers as $ind=>$val) {
							if($ind == "content-length") {
								$size=$val;
								break;
							}
						}
						if($size) {
							$this->curlOpts[CURLOPT_INFILESIZE]=$size;
						}
					}
				}
			}
		}
		$curl=$this->getCurl();
		$response=curl_exec($curl);
		$info=curl_getinfo($curl);
		curl_close($curl);

		$headersStr=substr($response, 0, $info["header_size"]);
		$this->lastHeaders = $this->parseHeader($headersStr);
		$body = substr($response, $info["header_size"]);
		$callReturn=[
			"body"=>$body,
			"headers"=>$this->lastHeaders,
			"headers_str"=>$headersStr,
			"info"=>$info,
		];
		$this->lastCall=$callReturn;
		return $callReturn;
	}
	function callBody()
	{
		return $this->call()["body"];
	}
	function callHeaders()
	{
		$this->curlOpts[CURLOPT_NOBODY]=true;
		$this->call();
		return $this->lastHeaders;
	}
	function curlSetOpt($opt,$val)
	{
		$this->curlOpts[$opt]=$val;
		return $this;
	}
	function downloadTo($file)
	{
		$fp = fopen($file, 'w+');
		$this->curlOpts[CURLOPT_RETURNTRANSFER] = false;
		$this->curlOpts[CURLOPT_HEADER] = false;
		$this->curlOpts[CURLOPT_FILE] = $fp;
		$ret=$this->call();
	}
	static function create()
	{
		return new static();
	}
}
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
    public function runShellOncePer(string $modifier, string $code, string $cmd): null|DockerUpriverServerShellResult
    {
        $date = new DateTime();
        $jsonFile = "data.json";
        $shellResult=null;
        if (!$this->isFile($jsonFile)) {
            $json = [
                "runner" => [
                    $code => $date->format("Y-m-d H:i:s")
                ]
            ];
            file_put_contents($jsonFile, json_encode($json, JSON_PRETTY_PRINT));
            $shellResult = $this->shellExec($cmd,false);
        } else {
            $json = json_decode(file_get_contents($jsonFile), true);
            $last = !empty($json["runner"][$code]) ? $json["runner"][$code] : false;
            if (!$last) {
                $json["runner"][$code] = (new DateTime())->format("Y-m-d H:i:s");
                $shellResult = $this->shellExec($cmd,false);
            } else {
                $lastDate = new DateTime($last);
                $lastDate->modify("+{$modifier}");

                if ($lastDate < (new DateTime())) {
                    $json["runner"][$code] = (new DateTime())->format("Y-m-d H:i:s");
                    $shellResult = $this->shellExec($cmd,false);
                }
            }
            file_put_contents($jsonFile, json_encode($json, JSON_PRETTY_PRINT));
        }
        return $shellResult;
    }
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
        $ret = $this->shellExec("docker compose ps --format json", false, true);
        $arr = $ret->getArrRet();

        foreach ($arr as $json) {
            $decoded = json_decode(trim($json), true);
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
    public function pushLog(string $str, $color=false, $newLine=true): void
    {
        $colors=[
            "red"=>"\033[0;31m",
            "green"=>"\033[0;32m",
        ];
        $endColor="\033[0m";
        $str = $str!==" "?trim($str):$str;

        if(!empty($colors) && !empty($colors[$color])) {
            echo $colors[$color].$str.$endColor.($newLine?(PHP_EOL."\r"):"");
        } else {
            echo $str.($newLine?(PHP_EOL."\r"):"");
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
    public function isEmptyDir($path)
    {
        if($this->isDir($path)) {
            $dir = scandir("data/mysql/data");
            return count($dir) === 2;
        }
        return false;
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
            2 => array("pipe", "w"),  // stderr - файл для записи
        );
        $cwd = pathinfo(__FILE__, PATHINFO_DIRNAME);
        $env = [
            "SOME_ENV_VAR" => 1
        ];
        $pipes = [];
        $tmpLog=uniqid("tmp").".log";
        if($printToTempFile) {
            $cmd="{$cmd} 1> {$tmpLog} 2> {$tmpLog}";
        } else {

        }

        $process = proc_open($cmd, $descriptorspec, $pipes, $cwd, null);
        stream_set_blocking($pipes[1], 0);
        stream_set_blocking($pipes[2], 0);

        $returnArr=[];
        $execResult=DockerUpriverServerShellResult::create($cmd);
        $exitCode=0;

        $tmpLogH=null;
        while (true) {

//            $this->pushLog("cicle 2!");

            if ($tmpLogH) {
                while ($stdout = fgets($tmpLogH, 20 * 1024)) {
                    if ($printProcess) {
                        $this->pushLog($stdout);
                    }
                    $execResult->pushArrRet($stdout);
                }
            }
            while ($stdout = fgets($pipes[2], 20 * 1024)) {
//                $this->pushLog("fread 2!");
                if ($printProcess) {
                    $this->pushLog($stdout);
                }
                $execResult->pushArrRet($stdout);
            }
            while ($stdout = fgets($pipes[1], 20 * 1024)) {
//                $this->pushLog("fread 1!");
                if ($printProcess) {
                    $this->pushLog($stdout);
                }
                $execResult->pushArrRet($stdout);
            }
            $state = proc_get_status($process);
            if (!$state["running"]) {
                $exitCode = $state["exitcode"];
                break;
            }
            usleep(30000);
        }

        $execResult->setExitCode($exitCode);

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
    public function prepareEnv()
    {
        if(!$this->isFile(".env")) {
            $this->pushLog("Создаю .env файл", "green");
            $ret=$this->shellExec("hostname");
            $hostname=trim($ret->getArrRetAsString(), false);
            $strtr=[
                "db_password"=>$this->getRandomString(),
                "redis_password"=>$this->getRandomString(),
                "backup_key"=>"backuppass",
                "rabbit_user"=>"upriver_server",
                "user_uid"=>$this->getUserId(),
                "rabbit_password"=>$this->getRandomString(),
                "mongo_user"=>"root",
                "mongo_password"=>$this->getRandomString(),
                "instance_name"=>$hostname,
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
                $this->pushLog("Ошибка установки docker","red");
                $this->pushLog($ret->getArrRetAsString());
                $success=false;
            } else {
                $success=true;
            }
        }
        if($success) {
            $composeCheck = $this->shellExec("docker compose version", false);
            if ($composeCheck->isOk()) {
                $success = true;
                $this->pushLog("docker compose plugin уже установлен", "green");
            } else {
                $this->pushLog("Устанавливаю docker compose plugin", "green");
                $this->mkdir("/usr/local/lib/docker/cli-plugins");
                $tmpPlugin = "/usr/local/lib/docker/cli-plugins/docker-compose.tmp";
                $targetPlugin = "/usr/local/lib/docker/cli-plugins/docker-compose";
                $res = $this->shellExec("curl -fSL https://github.com/docker/compose/releases/download/v2.29.1/docker-compose-linux-x86_64 -o {$tmpPlugin}");
                if (!$res->isOk()) {
                    if ($this->isFile($tmpPlugin)) {
                        unlink($tmpPlugin);
                    }
                    $success = false;
                } else {
                    rename($tmpPlugin, $targetPlugin);
                    $this->shellExec("chmod +x {$targetPlugin}");
                    $success = true;
                }
            }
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
    public function prepareConfigs($code)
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
                $this->shellExec("docker compose up -d --no-deps mongo",false);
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
                $this->shellExec("docker compose down", false);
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
                    $this->shellExec("chmod 0600 data/php/php8/crontabs/phpuser");
                }
                break;
            case "db":
                if(!$this->isFile("data/mysql/my.cnf.d/mysql.cnf")) {
                    $this->pushLog("Подготавливаю конфиг для {$code}");
                    $mysqlConf = file_get_contents("conf_for_copy/mysql.conf");
                    file_put_contents("data/mysql/my.cnf.d/mysql.cnf", $mysqlConf);
                    $this->shellExec("chown 1001:1001 data/mysql/my.cnf.d/mysql.cnf");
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
    public function prepareDirs($code)
    {
        $env = $this->getEnvData();

        $list=[
            "elastic"=>[
                "chown"=>"1000:root",
                "dirs"=>[
                    "data/elasticsearch",
                    "data/elasticsearch/nodes",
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
            ],
            "db_backup_preview"=>[
                "chown"=>"1001:1001",
                "dirs"=>[
                    "data/mysql_backup_preview",
                    "data/mysql_backup_preview/data",
                    "data/mysql_backup_preview/log",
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
        $ret=$this->shellExec("docker compose up -d {$code}", false);
        if($ret->isOk()) {
            $env = $this->getEnvData();
            $wait=120;
            while($wait>0) {
                $this->pushLog("Жду {$wait}");
                $wait--;
                sleep(2);
                $ret = $this->shellExec("docker compose ps --format json", false, true);
                $arr = $ret->getArrRet();
                foreach ($arr as $json) {
                    $decoded = json_decode($json, true);
                    if (!empty($decoded) && $decoded["Service"] === $code) {
                        if ($decoded["State"] === "running") {
                            if ($code === "db") {
                                $ping = $this->shellExec("docker compose exec -T -e MYSQL_PWD='{$env["MYSQL_ROOT_PASSWORD"]}' db mysqladmin ping -h 127.0.0.1 -uroot --silent", false, true);
                                if (!$ping->isOk()) {
                                    continue;
                                }
                            }
                            $this->pushLog("С контейнером [{$code}] все в порядке", "green");
                            $this->shellExec("docker compose --profile main down");
                            return true;
                        }
                    } else {
                        if(!$decoded) {
                            $this->pushLog("Не могу декодировать JSON: {$json}");
                        } else {
                            if($decoded["Service"] === $code) {
                                $this->pushLog("Получен State {$json["State"]}");
                            }

                        }
                    }
                }
            }
        }
        $this->shellExec("docker compose --profile main down", false);
//        $this->shellExec("docker compose stop {$code}", false);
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
class DockerUpriverServerNotify extends DockerUpriverServerBase
{
    public function __construct()
    {
        $env=$this->getEnvData();
        if(!empty($env["DISCORD_WEBHOOK"])) {
            $this->setDiscordWebhook($env["DISCORD_WEBHOOK"]);
        }
    }
    private $discordWebhook="";
    public function sendNotificationOncePer(string $modifier, string $code, string $str): void
    {
        $date = new DateTime();
        $jsonFile = "data.json";
        if (!$this->isFile($jsonFile)) {
            $json = [
                "notifier"=>[
                    $code => $date->format("Y-m-d H:i:s")
                ]
            ];
            file_put_contents($jsonFile, json_encode($json, JSON_PRETTY_PRINT));
            $this->sendNotification($str);
        } else {
            $json = json_decode(file_get_contents($jsonFile), true);
            $last = !empty($json["notifier"][$code]) ? $json["notifier"][$code] : false;
            if (!$last) {
                $json["notifier"][$code] = (new DateTime())->format("Y-m-d H:i:s");
                $this->sendNotification($str);
            } else {
                $lastDate = new DateTime($last);
                $lastDate->modify("+{$modifier}");

                if ($lastDate < (new DateTime())) {
                    $json["notifier"][$code] = (new DateTime())->format("Y-m-d H:i:s");
                    $this->sendNotification($str);
                }
            }
            file_put_contents($jsonFile, json_encode($json, JSON_PRETTY_PRINT));
        }
    }
    public function sendNotification(string $message): bool
    {
        $env=$this->getEnvData();
        $resp = CurlRequest::create()
            ->setUrl($this->getDiscordWebhook())
            ->setMethod("POST")
            ->setJsonBody([
                "content"=>"[{$env["INSTANCE_NAME"]}] ".$message
            ])
            ->callResponse();

        if($resp->isOk()) {
            return true;
        }
        return false;
    }
    public function run()
    {
        if (count($this->args) <= 1) {
            $this->pushLog("Нечего делать");
            return;
        }
        if (!empty($this->args[0])) {
            switch ($this->args[1]) {
                case "test":
                    $this->sendNotification("Тест! Если сообщение пришло, занчит все настроено правильно.");
                    break;
                case "discord":
                    if ($this->args[2] === "setup") {
                        $this->pushLog("Введите вебхук дискорда:");
                        $webHookUrl = readline("Вебхук: ");
                        $this->setDiscordWebhook($webHookUrl);
                        $ret = $this->sendNotification("Проверка уведомления");
                        $ret=true;
                        $env = $this->getEnvData();
                        if($ret) {
                            if(!empty($env["DISCORD_WEBHOOK"])) {
                                $curEnv = file_get_contents(".env");
                                $newEnv = str_replace("DISCORD_WEBHOOK={$env["DISCORD_WEBHOOK"]}", "DISCORD_WEBHOOK={$webHookUrl}",  $curEnv);
                                file_put_contents(".env", $newEnv);
                            } else {
                                file_put_contents(".env", "DISCORD_WEBHOOK={$webHookUrl}", FILE_APPEND);
                            }
                            $this->pushLog("Уведомления в дискорд настроены. Для проверки введите команду: ./control.php notify test","green");
                        }
                    }
                    break;
            }
        }

    }

    public function getDiscordWebhook(): string
    {
        return $this->discordWebhook;
    }

    public function setDiscordWebhook(string $discordWebhook): static
    {
        $this->discordWebhook = $discordWebhook;
        return $this;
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
            passthru("sudo ./control.php {$uid} ".'"'.implode('" "', $this->args).'"');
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
            case "vhosts":
                break;
            case "logs":
                $services = array_slice($this->args, 1, count($this->args)-1);
                $this->shellExec("docker compose logs --follow  --tail 100 ".(implode(" ", $services)));
                return;
                break;
            case "build":
                $services = array_slice($this->args, 1, count($this->args)-1);
                if(!empty($services)) {
                    $this->shellExec("docker compose build ".implode(" ", $services));
                }
                return;
                break;
            case "restart":
                $services = array_slice($this->args, 1, count($this->args)-1);
                if(!empty($services)) {
                    $this->shellExec("docker compose up -d --no-deps --force-recreate ".implode(" ", $services));
                }
                return;
                break;
            case "ps":
                $this->shellExec("docker compose ps");
                return;
                break;
            case "down":
                $this->shellExec("docker compose --profile main down");
                return;
                break;
            case "up":
                $this->shellExec("docker compose --profile main up -d");
                return;
                break;
            case "backup":
                $app=DockerUpriverServerBackup::create();
                break;
            case "notify":
                $app=DockerUpriverServerNotify::create();
                break;
            case "certbot":
                $app=DockerUpriverServerCertbot::create();
                break;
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
        echo "\r";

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
        $this->pushLog("docker","green");
        $this->pushLog($this->addDelimiter("up","Запустить контейнеры"));
        $this->pushLog($this->addDelimiter("down","Остановить контейнеры"));
        $this->pushLog("-");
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
        $this->pushLog($this->addDelimiter("backup versions",  "посмотреть версии бекапа"));
        $this->pushLog($this->addDelimiter("backup systemd install",  "добавить systemd сервис и таймер, для автоматического бекапа"));
        $this->pushLog($this->addDelimiter("backup backup",  "сделать бекап"));
        $this->pushLog($this->addDelimiter("backup mysql_as_query",  "бекап mysql через mysqldump с разбиением на файлы (data/backup/db/mysql_as_query)"));
        $this->pushLog($this->addDelimiter("backup restore_mysql_table [db] [table] [ver?]",  "восстановить таблицу из mysqldump-бекапа"));
        $this->pushLog($this->addDelimiter("backup restore_mysql_database [db] [ver?]",  "восстановить базу со всеми таблицами из mysqldump-бекапа"));
        $this->pushLog($this->addDelimiter("backup restore db [version?]",  "восстановить базы данных mysql из бекапа"));
        $this->pushLog($this->addDelimiter("backup restore data[:/path/in/data/dir?] [version?]",  "восстановить файлы, без указания пути восстанавливает vhosts"));
        $this->pushLog($this->addDelimiter("backup mount",  "Смонтировать бекап в backup_mount"));
        $this->pushLog($this->addDelimiter("backup unmount",  "Размонтировать backup_mount"));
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
                return;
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
                                        $res = $this->mysqlQuery("FLUSH PRIVILEGES");
                                        if($res->isOk()) {
                                            $this->pushLog("Пользователь [{$userName}] создан с паролем: {$password}", "green");
                                        } else {
                                            $this->pushLog("Не получилось выполнить FLUSH PRIVILEGES.","red");
                                        }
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
                    $this->shellExec("docker compose exec -T db mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]}");
                    break;
                case "query":
                    $query = str_replace( '"','\\"', $this->args[2]);
                    $env=$this->getEnvData();
                    $ret = $this->mysqlQuery($query);
                    if($ret->isOk()) {
                        $this->pushLog("Результат запроса:","green");
                        $this->pushLog($ret->getArrRetAsString());
                    } else {
                        $this->pushLog($ret->getArrRetAsString());
                        $this->pushLog("Ошибка выполнения запроса","red");
                    }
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

class DockerUpriverServerBackup extends DockerUpriverServerBase {

    private $maxIncrBackups=24;
    private bool $lastMysqlBackupWasFull=false;
    private string $hbDir="data/hb_cache";
    private DockerUpriverServerNotify $notifier;
    public function __construct()
    {
        $this->notifier=DockerUpriverServerNotify::create();
    }

    public function sendNotification(string $str)
    {
        $this->notifier->sendNotification($str);
    }
    private function initYandex()
    {
        $this->pushLog("Yandex!");
        $this->pushLog("Введите название хранилище (любую строку)\n\r[по умолчанию: yandex-cloud]");
//        echo PHP_EOL;
        $name=readline("")?:"yandex-cloud";

        $this->pushLog("Введите название бакета (оно должно быть создано):");
//        echo "\r";
        $bucket=readline("Бакет:");
        $this->isBlankError($bucket);

        $this->pushLog("Нужно создать статический ключ доступа. Для этого сначала создайте сервисный аккаунт, кликните на него и нажмите создать новый ключ.");
        $this->pushLog("Введите идентификатор ключа:");
//        echo PHP_EOL."\r";
        $keyId=readline("Идентификатор:");
        $this->isBlankError($keyId);

        $this->pushLog("Введите ключ:");
//        echo PHP_EOL."\r";
        $key=readline("Ключ:");
        $this->isBlankError($key);

        $this->pushLog("Введите путь [по умолчанию backup]:");
//        echo PHP_EOL."\r";
        $dir=readline("Директория")?:"backup";
        $this->isBlankError($dir);

        $fullCfg=[
            "destname {$name}",
            "type s3",
            "host storage.yandexcloud.net",
            "location ru",
            "bucket {$bucket}",
            "dir {$dir}",
            "accesskey {$keyId}",
            "secretkey {$key}",
            "class standard",
        ];

        $this->addDestination($fullCfg);
    }
    private function addDestination($arr)
    {
        $created=false;
        $destFile = "{$this->hbDir}/dest.conf";
        if (!$this->isFile($destFile)) {
            touch($destFile);
            $this->shellExec("chmod 0700 {$destFile}");
            $created=true;
        }

        $ret = file_put_contents($destFile, implode(PHP_EOL, $arr) . PHP_EOL, FILE_APPEND);
        if($ret) {
            if ($created) {
                $this->pushLog("Файл dest.conf успешно создан", "green");
            } else {
                $this->pushLog("В файл dest.conf добавлено новое хранилище", "green");
            }
        }


    }
    private function isBlankError($str) {
        if(!$str) {
            $this->pushLog("Введена пустая строка", "red");
            exit(1);
        }
    }
    private function initB2()
    {
        $this->pushLog("B2!");
    }
    private function initSsh()
    {
        $this->pushLog("SSH!");
    }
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
    private function initHbCache()
    {
        if(!$this->isDir($this->hbDir)) {
            $this->mkdir([
                $this->hbDir
            ], 0700, "root:root");
            $env=$this->getEnvData();
            $this->shellExec("./hb init -c {$this->hbDir} -k {$env["BACKUP_KEY"]}");
            $this->shellExec("./hb config -c {$this->hbDir} pack-remote-archives True");
            $this->shellExec("./hb config -c {$this->hbDir} cache-size-limit 0");
        }
    }
    public function downloadHBIfNotExists()
    {
        if(!$this->isFile("hb")) {
            $this->pushLog("Скачиваю hashbackup");
            CurlRequest::create()
                ->setMethod("GET")
                ->setUrl("https://www.hashbackup.com/download/hb-linux-64bit.tar.gz")
                ->downloadTo("hb.tar.gz");

            $this->shellExec("tar xzf hb.tar.gz");
            unlink("hb.tar.gz");
            if($this->isFile("hb")) {
                $res=$this->shellExec("./hb");
                if($res->isOk()) {
                    $this->pushLog("Hashbackup успешно скачан", "green");
                }
            }
        }

        /*
         * curl -L http://www.hashbackup.com/download/hb-linux-64bit.tar.gz\?attredirects\=0\&d\=1 -o hb.tar.gz
           tar xzf hb.tar.gz
           ./hb
           rm hb.tar.gz
         */
    }
    public function getLastBackupDir(): string
    {
        for($i=$this->maxIncrBackups;$i>0;$i--) {
            $check="data/backup/db/mysql/incr{$i}";
            if($this->isDir($check)) {
                return $check;
            }
        }
        $fullPath="data/backup/db/mysql/full";
        if($this->isDir($fullPath)) {
            return $fullPath;
        }
        return "";
    }
    public function localDirToContainerDir($dir)
    {
        if(!empty($dir)) {
            return str_replace("data/backup/db/mysql/", "/backup/", $dir);
        }
        return "";
    }
    public function getNextBackupDir(): string
    {
        $fullPath="data/backup/db/mysql/full";
        if($this->isDir($fullPath)) {
            $prevWas = true;
        } else {
            $prevWas = false;
        }
        for($i=1;$i<=$this->maxIncrBackups;$i++) {
            $check="data/backup/db/mysql/incr{$i}";
            if(!$this->isDir($check)) {
                if($prevWas) {
                    return $check;
                }
            } else {
                $prevWas=true;
            }
        }

        $this->shellExec("rm -rf data/backup/db/mysql/*");
        return $fullPath;
    }
    public function getPrepareSequence(): array
    {
        $sequence=[];
        $last=$this->getLastBackupDir();
        $full="data/backup/db/mysql/full";
        $sequence[]=[
            "target"=>$this->localDirToContainerDir($full),
            "params"=>$this->isDir("data/backup/db/mysql/incr1")?"--apply-log-only":""
        ];
        $gap=false;
        for($i=1;$i<=$this->maxIncrBackups;$i++) {
            $curIncr="data/backup/db/mysql/incr{$i}";
            $nextIncr="data/backup/db/mysql/incr".($i+1);
            if(!$this->isDir($curIncr)) {
                $gap=true;
                continue;
            }
            if($gap) {
                $this->pushLog("Цепочка инкрементальных бекапов повреждена: {$curIncr} есть, а предыдущей части нет. Восстановление этой версии невозможно","red");
                return [];
            }
            if(!$this->isFile("{$curIncr}/xtrabackup_checkpoints")) {
                $this->pushLog("Инкрементальная часть {$curIncr} повреждена (нет xtrabackup_checkpoints) — файлы этой версии, вероятно, были вырезаны retain-ом. Восстановление этой версии невозможно","red");
                return [];
            }
            $sequence[]=[
                "target"=>$this->localDirToContainerDir($full),
                "incr"=>$this->localDirToContainerDir($curIncr),
                "params"=>$this->isDir($nextIncr)?"--apply-log-only":"",
            ];
        }
        return $sequence;
    }
    public function mysqlCopyBack($preview=false): bool
    {
        if(!$preview) {
            if (!$this->isEmptyDir("data/mysql/data")) {
                $this->pushLog("Директория mysql базы не пустая. Удалить все внутри? Операция необратима [y/n]", "red");
                $isErase = readline("Удалить?");
                if ($isErase === "n") {
                    $this->pushLog("Операция восстановления прервана");
                    return false;
                }
            }
        }
        if(!$preview) {
            $isRunning = $this->isContainerRunning("db");
            if ($isRunning) {
                $this->pushLog("Контейнер в mysql запущен. Останавливаю.");
                $this->shellExec("docker compose stop db", false);
            }
            $this->shellExec("rm -rf data/mysql/data/*");
        }
        $res=$this->shellExec("docker compose run --rm --remove-orphans dbbackup xtrabackup --copy-back --target-dir=/backup/full ".($preview?"--datadir=/var/lib/mysql_preview":"--datadir=/var/lib/mysql"), false);
        if($res->isOk()) {
            $this->pushLog("Восстановление mysql успешно завершено","green");
            if(!$preview) {
                if (!empty($isRunning)) {
                    $this->pushLog("Запускаю mysql контейнер, так как он был запущен");
                    $this->shellExec("docker compose up -d --no-deps db", false);
                }
            }
        } else {
            $this->pushLog($res->getArrRetAsString());
            $this->pushLog("Ошибка восстановление mysql","red");
            return false;
        }

        return true;
    }
    public function mysqlPrepareBackup(): bool
    {
        $sequence=$this->getPrepareSequence();
        if(empty($sequence)) {
            $this->pushLog("Подготовка бекапа mysql прервана: цепочка бекапов повреждена","red");
            return false;
        }
        foreach ($sequence as $part) {
            //xtrabackup --prepare --apply-log-only --target-dir=/data/backups/base \
            //--incremental-dir=/data/backups/inc1
            $log="xtrabackup_restore.log";
            $addLog=" 1> {$log} 2> {$log}";
            if(!empty($part["incr"])) {
                $this->pushLog("накатываю инкрементальную часть {$part["incr"]}");
                $ret = $this->shellExec("docker compose run --rm --remove-orphans dbbackup xtrabackup --prepare {$part["params"]} --target-dir={$part["target"]} --incremental-dir={$part["incr"]} {$addLog}", false);
                if ($ret->isOk()) {
                    $this->pushLog("Успешно накатили {$part["incr"]}", "green");
                } else {
                    $this->pushLog(file_get_contents($log));
                    $this->pushLog("Ошибка!", "red");
                    return false;
                    break;
                }
            } else {
                $this->pushLog("Подготавливаю главную часть {$part["target"]}");
                $ret = $this->shellExec("docker compose run --rm --remove-orphans dbbackup xtrabackup --prepare {$part["params"]} --target-dir={$part["target"]}  {$addLog}", false);
                if ($ret->isOk()) {
                    $this->pushLog("Успешно подготовили {$part["target"]}", "green");
                } else {
                    $this->pushLog(file_get_contents($log));
                    $this->pushLog("Ошибка!", "red");
                    return false;
                    break;
                }
            }
        }
        return true;
    }
    public function removeExitedRunContainers(): void
    {
        $this->pushLog("Удаляю завершившиеся контейнеры docker compose run");
        $this->shellExec("docker ps -aq --filter status=exited --filter name=-run- | xargs -r docker rm", false);
    }
    public function mysqlBackup(): bool
    {
        $incrMaxNums=7;

        $env = $this->getEnvData();
        $xtraBackupLog = "last_xtrabackup.log";
        $toLog=" 1> {$xtraBackupLog} 2> {$xtraBackupLog}";
//        $toLog="";
        $lastBackup=$this->getLastBackupDir();
        $nextBackupDir=$this->getNextBackupDir();
        if($nextBackupDir === "data/backup/db/mysql/full") {
            $lastBackup="";
        }

        $lastBackupContainer=$this->localDirToContainerDir($lastBackup);
        $nextBackupDirContainer=$this->localDirToContainerDir($nextBackupDir);
        if($lastBackup && $lastBackup!==$nextBackupDir) {
            if(!$this->isDir($nextBackupDir)) {
                mkdir($nextBackupDir);
                $this->shellExec("chown 1001:1001 {$nextBackupDir}");
            }
            $this->pushLog("Запускаю инкрементальное резервное копирование при помощи xtrabackup. Лог тут: {$xtraBackupLog}");
            $this->lastMysqlBackupWasFull=false;

            $res = $this->shellExec("docker compose run --rm --remove-orphans dbbackup xtrabackup --user=root --password={$env["MYSQL_ROOT_PASSWORD"]} --backup --target-dir={$nextBackupDirContainer} --incremental-basedir={$lastBackupContainer} {$toLog}", true);
            if($res->isOk()) {
                $backupLog = file_get_contents($xtraBackupLog);
                if (mb_strpos($backupLog, "completed OK!") !== false) {
                    $this->pushLog("Инкрементальное резервное копирование mysql завершено","green");
                    return true;
                } else {
                    $this->pushLog($backupLog);
                    $this->pushLog("Инкрементальное резервное копирование mysql завершено с ошибкой","red");
                    $this->shellExec("rm -rf {$nextBackupDir}");
                }

            } else {
                $backupLog = file_get_contents($xtraBackupLog);
                $this->pushLog($backupLog);
                $this->pushLog("Инкрементальное резервное копирование mysql завершено с ошибкой","red");
                $this->shellExec("rm -rf {$nextBackupDir}");
            }
        } else {
//            $this->shellExec("rm -rf data/backup/db/mysql/full/*");
            $this->pushLog("Запускаю резервное копирование при помощи xtrabackup. Лог тут: {$xtraBackupLog}");
            $this->lastMysqlBackupWasFull=true;
            $res = $this->shellExec("docker compose run --rm --remove-orphans dbbackup xtrabackup --user=root --password={$env["MYSQL_ROOT_PASSWORD"]} --backup --target-dir=/backup/full 1> {$xtraBackupLog} 2> {$xtraBackupLog}", false);
            if (!$res->isOk()) {
                $backupLog = file_get_contents($xtraBackupLog);
                $this->pushLog($backupLog);
                $this->pushLog("Ошибка резервного копирования mysql", "red");
                $this->shellExec("rm -rf /backup/full");
            } else {
                $backupLog = file_get_contents($xtraBackupLog);
                if (mb_strpos($backupLog, "completed OK!") !== false) {
                    $this->pushLog("Резервное копирование mysql успешно завершено","green");
                    return true;
                }
            }
        }
        return false;
    }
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
                        mkdir($dbDir, 0777, true); // создаём и сам targetDir, если его ещё нет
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
                // заголовок дампа (SET NAMES и пр.) нужен в каждом файле: файлы проигрываются в отдельных сессиях
                fwrite($curFile, $header."--\n{$line}--\n\n");
                $mode="table";
                continue;
            }
            if(preg_match('/^-- Dumping data for table `(.+)`/', $line, $m)) {
                if($curFile) {
                    fclose($curFile);
                }
                $curFile=fopen("{$targetDir}/{$curDb}/{$m[1]}.data.sql", "w");
                fwrite($curFile, $header."--\n{$line}--\n\n");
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
            // хвост дампа (восстановление сессионных переменных): в отдельной сессии эти строки падают
            // (например SET TIME_ZONE=@OLD_TIME_ZONE -> NULL), а пользы не несут — пропускаем
            if(preg_match('/^\/\*!\d+ SET [A-Z_]+\s*=\s*@OLD_/', $line)) {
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
    public function mysqlBackupAsQuery(): bool
    {
        // Битрикс при импорте из 1С пересоздаёт эту временную таблицу. mysqldump
        // с --single-transaction тогда падает с Error 1412, а в бэкапе таблица не нужна.
        $ignoreTables=["b_xml_tree_import_1c"];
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

        $res=$this->shellExec("docker compose exec -T db mysql --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} -N -e \"SHOW DATABASES;\" 2> {$logFile}", false);
        if(!$res->isOk()) {
            $this->pushLog("Не удалось получить список баз данных","red");
            return false;
        }
        $skip=["information_schema","performance_schema","mysql","sys"];
        $dbs=[];
        $ignoreFlags=[];
        foreach($res->getArrRet() as $dbName) {
            $dbName=trim($dbName);
            if($dbName!=="" && !in_array($dbName, $skip) && preg_match('/^[A-Za-z0-9_$]+$/', $dbName)) {
                $dbs[]=escapeshellarg($dbName);
                foreach($ignoreTables as $table) {
                    $ignoreFlags[]="--ignore-table=".escapeshellarg($dbName.".".$table);
                }
            }
        }
        if(empty($dbs)) {
            $this->pushLog("Не найдено баз данных для резервного копирования","red");
            return false;
        }
        $dbList=implode(" ", $dbs);
        $ignoreList=implode(" ", $ignoreFlags);

        $this->pushLog("Запускаю резервное копирование mysql через mysqldump. Лог тут: {$logFile}");
        $this->pushLog("Из дампа исключены таблицы: ".implode(", ", $ignoreTables));
        $res=$this->shellExec("docker compose exec -T db mysqldump --host=127.0.0.1 -u root -p{$env["MYSQL_ROOT_PASSWORD"]} --single-transaction {$ignoreList} --databases {$dbList} 1> {$dumpFile} 2> {$logFile}", false);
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
        if(!$this->archiveMysqlAsQuery($targetDir)) {
            return false;
        }
        $this->pushLog("Резервное копирование mysql (mysqldump) успешно завершено. Архив {$targetDir}/backup.tar.gz","green");
        return true;
    }
    public function archiveMysqlAsQuery(string $targetDir): bool
    {
        if(!$this->isDir($targetDir)) {
            $this->pushLog("Директория {$targetDir} не найдена, архивировать нечего","red");
            return false;
        }
        $this->pushLog("Архивирую {$targetDir} в backup.tar.gz");
        // Архив сначала создаём рядом с директорией, иначе tar падает с "файл изменился во время чтения" (архив пишется в архивируемую директорию)
        $res=$this->shellExec("tar czf {$targetDir}.tar.gz.tmp -C {$targetDir} . && mv {$targetDir}.tar.gz.tmp {$targetDir}/backup.tar.gz", false);
        if(!$res->isOk() || !$this->isFile("{$targetDir}/backup.tar.gz")) {
            $this->pushLog("Архивация mysql_as_query завершилась с ошибкой","red");
            return false;
        }
        $this->shellExec("find {$targetDir} -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} +", false);
        return true;
    }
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
    public function mongoDbBackup(): bool
    {
        $mongoLog="last_mongo_backup.log";
        $ret = $this->shellExec("docker compose exec mongo mongodump --oplog -o /backup 1> {$mongoLog} 2> {$mongoLog}");
        if($ret->isOk()) {
            $this->pushLog(file_get_contents($mongoLog));
            $this->pushLog("Резервная копия mongo успешно сделана","green");
            return true;
        } else {
            $this->pushLog(file_get_contents($mongoLog));
            $this->pushLog("Резервная копия mongo завершилась с ошибкой" ,"red");
        }
        return false;
    }
    public function filesBackup(): bool
    {
        $hbLog="last_hashbackup.log";
        $excludeData=[
            "elasticsearch",
            "hb_cache",
            "mongo",
            "mysql"
        ];
        $excludeRoot=[
            "conf_for_copy",
            "data",
            ".git",
            "backup.lock"
        ];
        $backupList=[
            "data/mysql/my.cnf.d",
            "data/elasticsearch/stemmer_override.txt",
            "data/elasticsearch/synonyms.txt",
        ];
        foreach (new DirectoryIterator('data/') as $fileInfo) {
            if ($fileInfo->isDot()) continue;
            if(!in_array($fileInfo->getFilename(), $excludeData)) {
                $backupList[]="data/{$fileInfo->getFilename()}";
            }
        }
        foreach (new DirectoryIterator('./') as $fileInfo) {
            if ($fileInfo->isDot()) continue;
            if (!in_array($fileInfo->getFilename(), $excludeRoot)) {
                $backupList[] = "{$fileInfo->getFilename()}";
            }
        }

        $dirsList=implode(" ", $backupList);
        $this->pushLog("Начинаю резервное копирование файлов. Лог: {$hbLog}");
        $toLog="1>{$hbLog} 2>{$hbLog}";
        $toLogAppend="1>>{$hbLog} 2>>{$hbLog}";
//        $toLog="";
//        $toLogAppend="";
        $res=$this->shellExec("./hb backup -c {$this->hbDir} {$dirsList} {$toLog}");
        if($res->isOk()) {
            $this->pushLog("Резервное копирование файлов успешно завершено","green");
            $this->pushLog("Начинаю retain");
            // retain по расписанию (-s) работает пофайлово: вырезает отдельные файлы из старых версий.
            // Сеты xtrabackup/mongodump в data/backup атомарны на уровне директории, поэтому для них
            // отдельный retain по времени (-t): все копии внутри окна хранятся целиком.
            $retainList=array_map(fn($p)=>__DIR__."/{$p}", array_diff($backupList, ["data/backup"]));
            $retainDirs=implode(" ", $retainList);
            $res=$this->shellExec("./hb retain -c {$this->hbDir} -s1h7d4w3m {$retainDirs} {$toLogAppend}");
            if($res->isOk()) {
                $res=$this->shellExec("./hb retain -c {$this->hbDir} -t6m ".__DIR__."/data/backup {$toLogAppend}");
            }
            if($res->isOk()) {
                $this->pushLog("Операция retain успешно завершена","green");
            } else {
                $this->pushLog("Операция retain завершилась с ошибкой","red");
            }
        }
        return true;
    }
    public function prepareDirs(): void
    {
        if($this->isDir("data/backup/db/mongo")) {
            $this->shellExec("chown root:root data/backup/db/mysql");
        }
        if($this->isDir("data/backup/db/mysql")) {
            $this->shellExec("chown 1001:1001 data/backup/db/mysql");
        }
    }
    public function prepareDisaster():void
    {
        if(true/*!$this->isFile("disaster_restore.php")*/) {
            $data=[
                "hb_key"=>file_get_contents("data/hb_cache/key.conf"),
                "hb_dest"=>file_get_contents("data/hb_cache/dest.conf"),
                "dir"=>__DIR__,
            ];
            $cont=[
                '#!/usr/bin/env php',
                '<?php',
                '$data='.var_export($data,true).';',
                'array_shift($argv);',
                '$eol = PHP_EOL . "\r";',
                'if (empty($argv)) {',
                '    echo "Файл предназначен для восстановления полной потери данных в {$data["dir"]}. Продолжаем? [y/n]" . $eol;',
                '    $answer = readline("Ваш ответ: ");',
                '}',
                '',
                'if(!empty($argv) || $answer === "y") {',
                '    if (empty($argv)) {',
                '        $userId = intval(shell_exec("id -u"));',
                '        if ($userId !== 0) {',
                '            passthru("sudo ./disaster_restore.php {$userId}");',
                '        } else {',
                '            die("Скрипт должен быть запущен от обычного пользователя");',
                '        }',
                '    } else {',
                '        $userId=$argv[0];',
                '',
                '        mkdir("data");',
                '        mkdir("data/hb_cache", 0700, true);',
                '        file_put_contents("data/hb_cache/dest.conf", $data["hb_dest"]);',
                '        file_put_contents("data/hb_cache/key.conf", $data["hb_key"]);',
                '        passthru("chmod 0700 data/hb_cache/dest.conf");',
                '        passthru("chmod 0700 data/hb_cache/key.conf");',
                '',
                '        echo "Скачиваю hashbackup".$eol;',
                '        $hbInstall=file_get_contents("https://www.hashbackup.com/download/hb-linux-64bit.tar.gz");',
                '        file_put_contents("hb.tar.gz", $hbInstall);',
                '        passthru("tar xzf hb.tar.gz");',
                '        unlink("hb.tar.gz");',
                '        shell_exec("chmod +x hb");',
                '        passthru("./hb");',
                '        echo "Начинаю восстановление".$eol;',
                '        $exitCode=0;',
                '        passthru("./hb recover -c data/hb_cache --force", $exitCode);',
                '        passthru("./hb selftest -c data/hb_cache", $exitCode);',
                '        if(empty($exitCode)) {',
                '            passthru("yes | ./hb get -c data/hb_cache --orig ".__DIR__);',
                '            passthru("./control.php {$userId} backup disaster_restore");',
                '            unlink("data/hb_cache/testonly.conf");',
                '        }',
                '    }',
                '}',
            ];
            file_put_contents("disaster_restore.php",implode(PHP_EOL, $cont));
            $this->shellExec("chmod 0700 disaster_restore.php");
        }
    }
    public function isBackupLocked(): bool
    {
        return $this->isFile("backup.lock");
    }
    public function unlockBackup(): void
    {
        unlink("backup.lock");
    }
    public function lockBackup(): void
    {
        touch("backup.lock");
    }
    public function checkIsReady(): bool
    {
        if(!$this->isFile("data/hb_cache/dest.conf")) {
            return false;
        }
        if(!$this->isFile("data/hb_cache/key.conf")) {
            return false;
        }
        return true;
    }
    public function shutdown()
    {
        if(($this->args[1] ?? "") === "backup") {
            $this->removeExitedRunContainers();
        }
        $this->unlockBackup();
        $this->pushLog("Пока!","green");
    }
    public function run()
    {
        if($this->isBackupLocked()) {
            $this->pushLog("Резервное копирование заблокировано (может оно в процессе?)", "red");
            $this->sendNotification("Резервное копирование заблокировано: существует backup.lock (возможно, предыдущий запуск завис)");
            if(($this->args[1] ?? "") === "backup") {
                $this->removeExitedRunContainers();
            }
            return;
        }
        register_shutdown_function([$this, "shutdown"]);
        pcntl_signal(SIGINT,[$this, "shutdown"]);
        $this->lockBackup();

        if (count($this->args) <= 1) {
            $this->pushLog("Нечего делать");
            return;
        }
        $this->downloadHBIfNotExists();
        $this->initHbCache();
        $this->prepareDirs();
        if (!empty($this->args[0])) {
            switch ($this->args[1]) {
                case "systemd":
                    if($this->args[2] === "install") {
                        $env = $this->getEnvData();

                        $timer=[
                            "[Unit]",
                            "Description=Upriver Server backup each 1 hour",
                            "",
                            "[Timer]",
                            "OnBootSec=0min",
                            "OnCalendar=0/01:00:00",
                            "Unit=upriver-server-backup.service",
                            "Persistent=true",
                            "",
                            "[Install]",
                            "WantedBy=timers.target",
                        ];
                        $dir=__DIR__;
                        $service=[
                            "[Unit]",
                            "Description=Upriver Server backup",
                            "[Service]",
                            "WorkingDirectory={$dir}",
                            "ExecStart={$dir}/control.php {$env["PHP_USER"]} backup backup",
                            "Type=oneshot",
                        ];
                        $this->pushLog("Создаю файлы upriver-server-backup.timer и upriver-server-backup.service");
                        file_put_contents("/lib/systemd/system/upriver-server-backup.timer", implode(PHP_EOL, $timer));
                        file_put_contents("/lib/systemd/system/upriver-server-backup.service", implode(PHP_EOL, $service));
                        $this->pushLog("Перезагружаю демона");
                        $ret=$this->shellExec("systemctl daemon-reload", false);
                        if($ret->isOk()) {
                            $this->pushLog("Включаю и запускаю таймер");
                            $ret = $this->shellExec("systemctl enable upriver-server-backup.timer", false);
                            if($ret->isOk()) {
                                $ret = $this->shellExec("systemctl start upriver-server-backup.timer", false);
                            }
                        }
                        if($ret->isOk()) {
                            $this->pushLog("Автоматический запуск резервного копирования успешно настроен", "green");
                        } else {
                            $this->pushLog("Ошибка!", "red");
                        }
                    }
                    if($this->args[2] === "remove") {
                        $this->pushLog("Выключаю и останавливаю таймер");
                        $ret=$this->shellExec("systemctl disable upriver-server-backup.timer", false);
                        if($ret->isOk()) {
                            $ret = $this->shellExec("systemctl stop upriver-server-backup.timer", false);
                        }
                        if($ret->isOk()) {
                            $this->pushLog("Автоматический запуск резервного копирования успешно удален", "green");
                        } else {
                            $this->pushLog("Ошибка!", "red");
                        }
                    }
                    break;
                case "unmount":
                    if($this->isDir("backup_mount")) {
                        $this->pushLog("Убираю монтирование бекапа в backup_mount.");
                        $this->shellExec("fusermount -u backup_mount");
                        rmdir("backup_mount");
                    } else {
                        $this->pushLog("Похоже бекап не смонтирован","red");
                    }
                    break;
                case "mount":
                    if(!$this->isDir("backup_mount")) {
                        mkdir("backup_mount");
                    }
                    $this->pushLog("Монтирую  бекап в backup_mount. Не забудьте выполнить ./control.php backup unmount.");
                    $ret=$this->shellExec("./hb mount -a -c {$this->hbDir} -f backup_mount > /dev/null 2>&1 &");
                    if($ret->isOk()) {
                        $this->pushLog("Успех!","green");
                    }
                    break;
                case "versions":
                    $this->shellExec("./hb versions -c {$this->hbDir}");
                    break;
                case "mongo":
                    if(($this->args[2]??"") === "restore") {
                        $version=$this->args[3] ?? "";
                        $addVer=$version?" -r {$version}":"";

                        $this->shellExec("rm -rf data/backup/db/mongo/*");

                        $preparer=DockerUpriverServerPreparer::create();
                        $preparer->prepareDirs("mongo");
                        $preparer->prepareConfigs("mongo");

                        $res=$this->shellExec("yes | ./hb get -c {$this->hbDir} {$addVer} --orig ".__DIR__."/data/backup/db/mongo", false, true);

                        if($res->isOk()) {
                            if($this->isContainerRunning("mongo")) {
                                $res = $this->pushLog("docker compose stop mongo");
                            }
                            $res = $this->shellExec("docker compose up -d --no-deps mongo");
                            if ($res->isOk()) {
                                sleep(10);
                                $this->shellExec("docker compose exec mongo mongorestore --oplogReplay /backup");
                            }
                        } else {
                            $this->pushLog($res->getArrRetAsString());
                            $this->pushLog("Файлы резервной копии mongo загрузить не удалось","red");
                        }
                    }
                    break;
                case "disaster_restore":
                    passthru("./control.php {$this->getUserId()} backup restore db");
                    $preparer=DockerUpriverServerPreparer::create();
                    $preparer->prepareDirs("elastic");
                    $preparer->prepareConfigs("elastic");
                    $preparer->prepareDirs("mongo");
                    $preparer->prepareConfigs("mongo");
                    $res=$this->shellExec("docker compose up -d --no-deps mongo");
                    if($res->isOk()) {
                        sleep(10);
                        $this->shellExec("docker compose exec mongo mongorestore --oplogReplay /backup");
                    }
                    $this->shellExec("docker compose down");

                    break;
                case "db_preview":
                    $version=$this->args[2] ?? "";
                    $this->pushLog("Останавливаю базу данных для превью");
                    $this->shellExec("docker compose --profile db_backup_preview down", false);

                    $this->pushLog("Удаляю текущий бекап mysql (из-за этого следующий бекап будет полным)");
                    $this->shellExec("rm -rf data/backup/db/mysql");
                    $this->pushLog("Удаляю текущий предпросмотр mysql");
                    $this->shellExec("rm -rf data/mysql_backup_preview");
                    $this->pushLog("Получаю файлы ".(__DIR__."/data/backup/db/mysql"));
                    $addVer=$version?" -r {$version}":"";
                    $res=$this->shellExec("./hb get -c {$this->hbDir} {$addVer} --orig ".__DIR__."/data/backup/db/mysql", false, true);
                    if($res->isOk()) {
                        $ret=$this->mysqlPrepareBackup();
                        if($ret) {
                            DockerUpriverServerPreparer::create()
                                ->prepareDirs("db_backup_preview");
                            $ret = $this->mysqlCopyBack(true);
                            if ($ret) {
                                $this->shellExec("rm -rf data/backup/db/mysql/*");
                                $this->pushLog("База данных mysql успешно восстановлена для предпросмотра", "green");
                                $this->pushLog("Запускаю БД. Нажмите Ctrl+C для выхода", "green");
                                $this->shellExec("docker compose --profile db_backup_preview up");
                            } else {
                                $this->shellExec("Удаляю подготовленную резервную копию mysq. Следующая резервная копия будет полной.");
                                $this->shellExec("rm -rf data/backup/db/mysql/*");
                            }
                        } else {
                            $this->pushLog("Подготовительный этап восстановления базы данных mysql завершен с ошибкой","red");
                        }
                    }

                    break;
                case "restore":
                    $version=$this->args[3] ?? "";
                    $ex=explode(":", $this->args[2]);
                    $secondParam=$ex[0];
                    if($secondParam === "data" || $this->args[2] === "all") {
//                        $this->pushLog("Удаляю текущий бекап mysql (из-за этого следующий бекап будет полным)");
//                        $this->shellExec("rm -rf data/backup/db/mysql");
//                        $this->pushLog("Удаляю текущий предпросмотр mysql");
//                        $this->shellExec("rm -rf data/mysql_backup_preview");
                        $addVer=$version?" -r {$version}":"";
                        $dir="/data";
                        if(!empty($ex[1])) {
                            $dir="{$dir}{$ex[1]}";
                        } else {
                            $dir="{$dir}/vhosts";
                        }
                        $this->pushLog("Получаю файлы ".(__DIR__.$dir));
                        $res=$this->shellExec("yes | ./hb get -c {$this->hbDir} {$addVer} --delete --orig ".__DIR__."{$dir}", false, true);
                        if($res->isOk()) {
                            $this->pushLog("Восстановление {$dir} прошло успешно","green");
                        } else {
                            $this->pushLog($res->getArrRetAsString());
                            $this->pushLog("Восстановление {$dir} завершилось с ошибкой","red");

                        }
                    }
                    if($secondParam === "db" || $this->args[2] === "all") {
                        $this->pushLog("Удаляю текущий бекап mysql (из-за этого следующий бекап будет полным)");
                        $this->shellExec("rm -rf data/backup/db/mysql");
                        $this->pushLog("Получаю файлы ".(__DIR__."/data/backup/db/mysql"));
                        $addVer=$version?" -r {$version}":"";
//                        die("./hb get -c {$this->hbDir} {$addVer} --orig ".__DIR__."/data/backup/db/mysql");
                        $res=$this->shellExec("./hb get -c {$this->hbDir} {$addVer} --orig ".__DIR__."/data/backup/db/mysql", false, true);
                        if($res->isOk()) {
                            $ret=$this->mysqlPrepareBackup();
                            if($ret) {
                                DockerUpriverServerPreparer::create()
                                    ->prepareDirs("db");
                                $ret = $this->mysqlCopyBack();
                                if ($ret) {
                                    $this->shellExec("rm -rf data/backup/db/mysql/*");
                                    $this->pushLog("База данных mysql успешно восстановлена", "green");
                                }
                            } else {
                                $this->pushLog("Подготовительный этап восстановления базы данных mysql завершен с ошибкой","red");
                            }
                        } else {
                            $this->shellExec($res->getArrRetAsString());
                            $this->pushLog("Ошибка восстановления базы данных","red");
                        }
                    }
                    break;
                case "prepare_disaster":
                    $this->prepareDisaster();
                    break;
                case "backup":
                    $ret=$this->checkIsReady();
                    if(!$ret) {
                        $this->sendNotification("Резервное не настроено, но почему-то запущено. Уведомляю на всякий случай.");
                        $this->pushLog("Резервное копирование не настроено", "red");
                        return;
                    }
                    $this->prepareDisaster();

                    $ret=$this->mysqlBackup();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование mysql завершилось с ошибкой");
                        $this->pushLog("Резервное копирование mysql завершилось с ошибкой","red");
                        return;
                    }
                    if($this->lastMysqlBackupWasFull) {
                        $this->pushLog("xtrabackup был полным — запускаю бекап mysql через mysqldump (mysql_as_query)");
                        $ret=$this->mysqlBackupAsQuery();
                        if(!$ret) {
                            $this->sendNotification("Резервное копирование mysql (mysqldump) завершилось с ошибкой");
                            $this->pushLog("Резервное копирование mysql (mysqldump) завершилось с ошибкой","red");
                        }
                    }

                    $ret=$this->mongoDbBackup();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование mongo завершилось с ошибкой");
                        $this->pushLog("Резервное копирование mongo завершилось с ошибкой","red");
                        return;
                    }

                    $ret=$this->filesBackup();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование файлов завершилось с ошибкой");
                        $this->pushLog("Резервное копирование файлов завершилось с ошибкой","red");
                        return;
                    }

                    $this->notifier->sendNotificationOncePer("7 days", "backup","Резервное копирование завершено");
                    $this->pushLog("Резервное копирование завершено","green");
                    if($res=$this->runShellOncePer("1 day","hashbackup_upgrade","./hb upgrade")) {
                        if($res->isOk()) {
                            $this->pushLog("Обновление Hashbackup успешно выполнено","green");
                        } else {
                            $this->pushLog("Обновление Hashbackup не удалось","green");
                        }
                    } else {
                        $this->pushLog("Еще не время обновлять Hashbackup");
                    }

                    break;
                case "mysql_as_query":
                    $ret=$this->mysqlBackupAsQuery();
                    if(!$ret) {
                        $this->sendNotification("Резервное копирование mysql (mysqldump) завершилось с ошибкой");
                    }
                    break;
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
                case "add_destination":
                    $this->pushLog("Введите тип удаленного хранилища:");
                    $this->pushLog("1 - ssh");
                    $this->pushLog("2 - backblaze b2");
                    $this->pushLog("3 - yandex cloud");
                    $this->pushLog("4 - directory");

                    $type = readline("Хранилище: ");
                    switch ($type) {
                        case "1":
                            $this->initSsh();
                            break;
                        case "2":
                            $this->initB2();
                            break;
                        case "3":
                            $this->initYandex();
                            break;
                        case "4":
                            $this->initDirectory();
                            break;
                    }

                    break;
            }
        }
    }
}
class DockerUpriverServerCertbot extends DockerUpriverServerBase {
    private function getNginxSslCfg(array $domains): string
    {
        $domainsStr=implode(" ", $domains);
        $nginxCfg = [
            "server {",
            '  set $sname \''.$domains[0].'\';',
            "  server_name {$domainsStr};",
            "  ssl_certificate /etc/letsencrypt/live/{$domains[0]}/fullchain.pem;",
            "  ssl_certificate_key /etc/letsencrypt/live/{$domains[0]}/privkey.pem;",
            "  location /.well-known/acme-challenge/ {",
            "    root /var/www/certbot;",
            "  }",
            "  include 'conf/enable_https.conf';",
            "}",
        ];
        return implode(PHP_EOL, $nginxCfg);
    }
    public function run()
    {
        if (count($this->args) <= 1) {
            $this->pushLog("Нечего делать");
            return;
        }
        if (!empty($this->args[0])) {

            if (!$this->isContainerRunning($this->args[0])) {
                $this->pushLog("Контейнер не запущен", "red");
                return;
            }
            switch ($this->args[1]) {
                case "register":
                    $res=$this->shellExec("docker compose exec certbot certbot --agree-tos --email {$this->args[2]}",false, true);
                    if($res->isOk()) {
                        $this->pushLog("Операция прошла успешно, теперь вы можете получать сертификаты","green");
                    } else {
                        $this->pushLog($res->getArrRetAsString());
                        $this->pushLog("Операция завершилась с ошибкой","red");
                    }
                    break;
                case "setup_cloudflare":
                    $cfgPath="data/certbot/secret/cloudflare.ini";
                    if($this->isFile($cfgPath)) {
                        $this->pushLog("Cloudflare уже настроен. Продолжение затрет текущую конфигурацию.","red");
                    }

                    //dns_cloudflare_api_token =
                    $this->pushLog("Введите ключ у которого есть доступ к домен, сертификат к которому вы хотите получить.");
                    $this->pushLog("Создать вы его можете на странице: https://dash.cloudflare.com/profile/api-tokens");
                    $token = readline("Токен:");
                    echo PHP_EOL."\r";
                    $this->pushLog("Введен токен: {$token}");
                    $resp=CurlRequest::create()
                        ->setMethod("GET")
                        ->setUrl("https://api.cloudflare.com/client/v4/user/tokens/verify")
                        ->addHeaders([
                            "Content-Type: application/json",
                            "Authorization: Bearer {$token}",
                        ])
                        ->callResponse();
                    $json = $resp->getBodyAsJson();
                    if($json["success"] === true) {
                        $this->pushLog("Токен в порядке, создаю файл: {$cfgPath}","green");
                        $this->mkdir(["data/certbot/secret", 0700]);
                        $ret = file_put_contents($cfgPath, "dns_cloudflare_api_token = {$token}");
                        if($ret) {
                            $this->pushLog("Файл успешно записан","green");
                        }
                    } else {
                        $this->pushLog("Токен введен с ошибкой", "red");
                    }
                    break;
                case "add":
                case "add_cloudflare":
                    $success=false;
                    $domains = array_slice($this->args, 2, count($this->args)-2);
                    if(empty($domains)) {
                        $this->pushLog("Не передано ни одного домена", "red");
                    } else {
                        $domainsStr=" -d ".implode(" -d ", $domains);

                        $addParams=" --webroot -w /var/www/certbot";
                        if($this->args[1] === "add_cloudflare") {
                            $addParams=" --dns-cloudflare --dns-cloudflare-credentials /secret/cloudflare.ini ";
                        }
                        $cmd="docker compose exec certbot certbot -n --agree-tos --expand certonly {$domainsStr} {$addParams}";

                        $res=$this->shellExec($cmd,true);
                        if($res->isOk()) {
                            $success=true;
                            $this->pushLog("Сертификат успешно получен","green");
                        } else {
                            if(strpos( $res->getArrRetAsString(), "You should register before running non-interactively") !== false) {
                                $this->pushLog("Введите емайл, для получения уведомлений об окончании срока действия сертификатов:");
                                $email = readline("Ваш email:");
                                if($email) {
                                    echo PHP_EOL."\r";
                                    $this->pushLog("Введенный email: {$email}");
                                    $cmd .= " -m \"{$email}\"";
                                    $res=$this->shellExec($cmd, false, true);
                                    if($res->isOk()) {
                                        $success=true;
                                        $this->pushLog("Сертификат успешно получен","green");
                                    } else {
                                        $this->pushLog($res->getArrRetAsString());
                                        $this->pushLog("Операция завершилась с ошибкой","red");
                                    }
                                } else {
                                    $this->pushLog("Емайл не введен, получение сертификата  невозможно", "red");
                                }
                            } else {
                                $this->pushLog($res->getArrRetAsString());
                                $this->pushLog("Операция завершилась с ошибкой", "red");
                            }

                        }
                        if($success) {
                            $nginxCfg=$this->getNginxSslCfg($domains);
                            $confPath="data/nginx/conf.d/{$domains[0]}.conf";
                            if(!$this->isFile($confPath)) {
                                $this->pushLog("Записываю конфиг для nginx: {$confPath}");
                                $ret = file_put_contents($confPath, $nginxCfg);
                                if($ret) {
                                    $vhostPath="data/vhosts/{$domains[0]}";
                                    if ($this->isDir("data/vhosts/{$domains[0]}")) {
                                        $toHttps = "data/vhosts/{$domains[0]}/.to_https";
                                        $this->pushLog("Создаю файл для https редиректов: {$toHttps}");
                                        touch($toHttps);
                                        $env = $this->getEnvData();
                                        $this->shellExec("chown {$env["PHP_USER"]}:{$env["PHP_GROUP"]} $toHttps");
                                        $this->pushLog("Перезагружаю конфигурацию nginx");
                                        $this->shellExec("./control.php {$this->getUserId()} nginx reload");
                                    } else {
                                        $this->pushLog("Файл для редиректов не создан, так как не найдена дирректория {$vhostPath}");
                                    }
                                } else {
                                    $this->pushLog("Не получилось записать конфиг nginx", "red");
                                }
                            } else {
                                $this->pushLog("Конфиг nginx уже был создан. Затирать его не будем.", "green");
                            }
                        }
                    }
                    break;
            }
        }
    }
}

if(realpath($_SERVER["argv"][0] ?? "") === __FILE__) {
    array_shift($argv);
    DockerUpriverServer::create()
        ->setArgs($argv)
        ->run();
}
