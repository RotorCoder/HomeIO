<?php
// logger.php - Daily log files for HomeIO's scripts and pages (logs/<appname>_<date>.log next to the script), and a
// PID file so a CLI script can't run twice. Loaded from $config['sharedpath'] (/var/www/html/shared/logger.php);
// homeio/shared/logger.php is the same file, kept in the repository. Alerts go out by ntfy (shared/notify.php).

// Slim and PSR classes for the api/ files: /var/www/html/vendor, next to this file's folder (/var/www/html/shared) or one
// further up (a copy inside a site folder, e.g. the demo's homeio-demo/shared)
require is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../../vendor/autoload.php';

date_default_timezone_set('America/Detroit');

ini_set('error_reporting', E_ALL);
ini_set('display_errors', true);

function error_handler($errno, $errstr) {
    global $last_error;
    $last_error = $errstr;
}

set_error_handler('error_handler');

class logger {

    public static $my_version = '1.1';
    private $is_cli;

    public $config = array(
        "logfolder" => "logs",
        "loglife"   => 7,
        "appname"   => "",
        "mode"      => "dev"
    );

    private $start_time;
    private $log_dir;
    private $pidrunning;
    private $pidfilename;

    function __construct($appname, $cwd, $mode = "dev") {
        global $last_error;
        $this->is_cli = (php_sapi_name() === 'cli');

        // Remember the current working directory, because PHP will forget this when the destructor runs
        $this->config['logfolder'] = $cwd."/".$this->config['logfolder'];
        $this->config['mode'] = $mode;
        $this->config['appname'] = $appname;
        $this->start_time = microtime(true);

        $this->log_dir = $this->config['logfolder'];
        if (!file_exists($this->log_dir) && !mkdir($this->log_dir, 0777, true)) {
            error_log("logger: failed to create log directory {$this->log_dir}: $last_error");
        }

        $this->pidfilename = $this->log_dir.'/'.$this->config['appname'] . '.pid';
        $this->pidrunning = false;

        // Only test for PID in CLI mode since Apache reuses PIDs
        if ($this->is_cli) {
            if (file_exists($this->pidfilename)) {
                $pid = (int)trim(file_get_contents($this->pidfilename));
                // PIDs are reused after a reboot, so also check the process is this same script
                $cmdline = @file_get_contents("/proc/$pid/cmdline");
                if ($pid > 0 && posix_kill($pid, 0) && $cmdline !== false
                   && strpos($cmdline, basename($_SERVER['SCRIPT_FILENAME'])) !== false) {
                    $this->pidrunning = true;
                }
            }

            if (!$this->pidrunning) {
                file_put_contents($this->pidfilename, getmypid());
            } else {
                $exec_time = round(microtime(true) - $this->start_time, 2);
                $this->logInfoMsg("Ending execution at ".date("Y-m-d H:i:s")." after ".$exec_time." seconds");
                exit();
            }
        }
    }

    public function logInfoMsg($msg) {
        $this->write("[".date("D M d H:i:s.u Y")."] [INFO] ".$msg);
    }

    public function logErrorMsg($msg) {
        $this->write("[".date("D M d H:i:s.u Y")."] [ERROR] ".$msg);
    }

    public function logAlertMsg($msg) {
        $this->write("[".date("D M d H:i:s.u Y")."] [ALERT] ".$msg);
    }

    private function write($fullmsg) {
        $this->logMsg($fullmsg);
        if ($this->is_cli && $this->config['mode'] == "dev") {
            echo "".$fullmsg."<br>\n";
        }
    }

    private function logPurge() {
        if (file_exists($this->config['logfolder'])) {
            foreach (new DirectoryIterator($this->config['logfolder']) as $fileInfo) {
                if ($fileInfo->isDot()) {
                    continue;
                }
                $age = time() - $fileInfo->getCTime();
                $agedays = $age / 86400;
                $maxage = $this->config['loglife'] * 86400;
                if ($fileInfo->isFile() && ($age >= $maxage)) {
                    $this->logInfoMsg("Purging log file: ".$fileInfo->getRealPath().", age is ".$agedays." days.");
                    unlink($fileInfo->getRealPath());
                }
            }
        }
    }

    private function logMsg($message, $appoverride = "") {
        $log_dir = $this->config['logfolder'];
        $name = $appoverride == "" ? $this->config['appname'] : $appoverride;
        file_put_contents($log_dir.'/'.$name.'_'.date('d-M-Y').'.log', $message."\n", FILE_APPEND);
    }
}
