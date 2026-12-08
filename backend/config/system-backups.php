<?php

$xamppMysqlBin = 'C:/xampp/mysql/bin/';

return [
    'directory' => 'system-backups',
    'retention_days' => (int) env('SYSTEM_BACKUP_RETENTION_DAYS', 14),
    'timeout' => (int) env('SYSTEM_BACKUP_TIMEOUT', 3600),
    'mysqldump_binary' => env(
        'MYSQLDUMP_BINARY',
        PHP_OS_FAMILY === 'Windows' && is_file($xamppMysqlBin.'mysqldump.exe')
            ? $xamppMysqlBin.'mysqldump.exe'
            : 'mysqldump',
    ),
    'mysql_binary' => env(
        'MYSQL_BINARY',
        PHP_OS_FAMILY === 'Windows' && is_file($xamppMysqlBin.'mysql.exe')
            ? $xamppMysqlBin.'mysql.exe'
            : 'mysql',
    ),
];
