<?php

$databases['default']['default'] = [
  'database' => getenv('DB_NAME'), 'username' => getenv('DB_USER'),
  'password' => getenv('DB_PASSWORD'), 'host' => getenv('DB_HOST'),
  'port' => getenv('DB_PORT') ?: '3306', 'prefix' => '', 'driver' => 'mysql',
  'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
  'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
];
$settings['hash_salt'] = getenv('HASH_SALT');
$settings['config_sync_directory'] = dirname($app_root) . '/config/base/sync';
$settings['file_private_path'] = '/var/www/private';
$config['jsonapi.settings']['read_only'] = FALSE;
