<?php

/**
 * @file
 * Dry run only: what every story's alias would be under the current rules.
 *
 * Runs pathauto (forced, so migrated stories with automatic aliasing off are
 * included) over every story inside a transaction and rolls it back. Nothing
 * is written. Output: scripts-dev/story_alias_dryrun.csv, one row per story.
 *
 * Usage: drush scr scripts-dev/story_alias_dryrun.php
 */

$db = \Drupal::database();
$generator = \Drupal::service('pathauto.generator');
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$nids = $db->query("SELECT nid FROM {node_field_data} WHERE type = 'story' AND default_langcode = 1 ORDER BY nid")->fetchCol();
$off = array_flip($db->query("SELECT name FROM {key_value} WHERE collection = :c AND value = :off", [':c' => 'pathauto_state.node', ':off' => 'i:0;'])->fetchCol());
$grouped = array_flip($db->query("SELECT DISTINCT entity_id FROM {group_relationship_field_data} WHERE plugin_id = 'group_node:story'")->fetchCol());
$alias_of = fn($nid) => $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id DESC LIMIT 1", [':p' => "/node/$nid"])->fetchField();

$rows = [];
$transaction = $db->startTransaction();
try {
  foreach (array_chunk($nids, 200) as $chunk) {
    foreach ($node_storage->loadMultiple($chunk) as $nid => $node) {
      $old = $alias_of($nid);
      $generator->updateEntityAlias($node, 'bulkupdate', ['force' => TRUE]);
      $rows[] = [$nid, isset($off[$nid]) ? 'off' : 'on', isset($grouped[$nid]) ? 'grouped' : 'ungrouped', (int) $node->isPublished(), $old, $alias_of($nid)];
    }
    $node_storage->resetCache($chunk);
  }
}
finally {
  $transaction->rollBack();
}
$log = fopen(DRUPAL_ROOT . '/../scripts-dev/story_alias_dryrun.csv', 'w');
fputcsv($log, ['nid', 'automatic_alias', 'grouped', 'published', 'current_alias', 'new_alias']);
foreach ($rows as $row) {
  fputcsv($log, $row);
}
fclose($log);
print count($rows) . " stories checked (rolled back)\n";
