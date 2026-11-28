<?php

// This suite migrates and destroys tables. Refuse ordinary application databases.
$database = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE');
$host = $_ENV['DB_HOST'] ?? getenv('DB_HOST');
if (! is_string($database) || preg_match('/^kaura_test(?:_[a-z0-9_]+)?$/', $database) !== 1 || ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    throw new RuntimeException('PostgreSQL tests require a local disposable kaura_test database.');
}
if (is_file(dirname(__DIR__, 2).'/bootstrap/cache/config.php')) {
    throw new RuntimeException('Remove cached application configuration before running database tests.');
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
