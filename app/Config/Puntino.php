<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Puntino system settings. Override from .env with the "puntino." prefix,
 * e.g. puntino.gitBinary = "C:/Program Files/Git/cmd/git.exe"
 */
class Puntino extends BaseConfig
{
    /** Git executable used by the Updates page. Use an absolute path when the web server's PATH has no git. */
    public string $gitBinary = 'git';

    /** Remote that updates are fetched and pulled from. Never taken from a request. */
    public string $updateRemote = 'origin';

    /** Branch updates follow until an admin chooses another on the Updates page. */
    public string $updateBranch = 'main';

    /** Database backups kept in writable/backups. 0 keeps everything. */
    public int $backupRetention = 10;

    /** mysqldump executable. When it is missing or fails, a pure-PHP dump is written instead. */
    public string $backupMysqldumpPath = 'mysqldump';
}
