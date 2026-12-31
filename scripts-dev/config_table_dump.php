<?php

/**
 * @file
 * Writes a site's active configuration to YAML straight from its config table.
 *
 * Works without bootstrapping Drupal, so it can read a database whose schema
 * is older or newer than the code on disk (before and after a core upgrade).
 * Two dumps can then be compared and only the files an upgrade changed copied
 * into config/<site>/.
 *
 * Usage (inside the web container):
 *   php scripts-dev/config_table_dump.php <schema> <output dir>
 */

use Drupal\Component\Serialization\Yaml;

require __DIR__ . '/../vendor/autoload.php';

[$schema, $out] = [$argv[1] ?? NULL, $argv[2] ?? NULL];
if (!$schema || !$out) {
  fwrite(STDERR, "Usage: php config_table_dump.php <schema> <output dir>\n");
  exit(1);
}

$pdo = new PDO(
  'mysql:host=' . (getenv('DUMP_DB_HOST') ?: 'db') . ';dbname=' . $schema . ';charset=utf8mb4',
  getenv('DUMP_DB_USER') ?: 'root',
  getenv('DUMP_DB_PASS') ?: 'root',
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$count = 0;
foreach ($pdo->query('SELECT collection, name, data FROM config ORDER BY collection, name') as $row) {
  // Collections are stored as directories, dots becoming separators, the way
  // Drupal's FileStorage lays them out.
  $dir = rtrim($out . '/' . str_replace('.', '/', $row['collection']), '/');
  if (!is_dir($dir)) {
    mkdir($dir, 0777, TRUE);
  }
  $data = unserialize($row['data'], ['allowed_classes' => FALSE]);
  file_put_contents($dir . '/' . $row['name'] . '.yml', Yaml::encode($data));
  $count++;
}
echo "$schema: $count config objects written to $out\n";
