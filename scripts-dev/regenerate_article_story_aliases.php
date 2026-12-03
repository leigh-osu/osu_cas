<?php

/**
 * @file
 * Brings migrated stories aliased /article/<title> under their group.
 *
 * D7 aliased group articles as /<group>/article/<title>, but 2,373 migrated
 * stories arrived as plain /article/<title> with no group in the address.
 * Every one of them is in a group now. This regenerates their aliases under
 * the current rules (/<first group's path>/article/<title>) and turns
 * automatic aliasing on for them, so later title or group changes are
 * followed. The old address becomes a redirect. Nodes are not saved.
 *
 * Only stories whose current alias is exactly /article/<one segment> and whose
 * automatic aliasing is off are touched. A story that would not land in
 * /<group>/article/ (no group, or a group without a path) is skipped.
 *
 * The dry run does the real work in a transaction and rolls it back.
 * Writes scripts-dev/regenerate_article_story_aliases.<mode>.csv.
 *
 * Usage:
 *   drush scr scripts-dev/regenerate_article_story_aliases.php
 *   drush scr scripts-dev/regenerate_article_story_aliases.php -- --apply
 */

use Drupal\pathauto\PathautoState;

$apply = in_array('--apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$generator = \Drupal::service('pathauto.generator');
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$state = \Drupal::keyValue('pathauto_state.node');

$off = array_flip($db->query("SELECT name FROM {key_value} WHERE collection = :c AND value = :off", [':c' => 'pathauto_state.node', ':off' => 'i:0;'])->fetchCol());
$alias_of = fn($nid) => $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id DESC LIMIT 1", [':p' => "/node/$nid"])->fetchField();
$nids = [];
foreach ($db->query("SELECT nid FROM {node_field_data} WHERE type = 'story' AND default_langcode = 1 ORDER BY nid")->fetchCol() as $nid) {
  if (isset($off[$nid]) && preg_match('#^/article/[^/]+$#', (string) $alias_of($nid))) {
    $nids[] = $nid;
  }
}

$transaction = $db->startTransaction();
$changed = $skipped = [];
try {
  foreach (array_chunk($nids, 200) as $chunk) {
    foreach ($node_storage->loadMultiple($chunk) as $nid => $node) {
      $old = $alias_of($nid);
      // A savepoint per node, so one that lands somewhere unexpected can be
      // put back without disturbing the rest.
      $savepoint = $db->startTransaction();
      $generator->updateEntityAlias($node, 'bulkupdate', ['force' => TRUE]);
      $new = $alias_of($nid);
      if (!preg_match('#^/[^/]+/article/[^/]+$#', (string) $new)) {
        $savepoint->rollBack();
        $skipped[$nid] = [$old, $new];
        continue;
      }
      unset($savepoint);
      $state->set($nid, PathautoState::CREATE);
      $changed[$nid] = [$old, $new];
    }
    $node_storage->resetCache($chunk);
  }
}
catch (\Throwable $e) {
  $transaction->rollBack();
  throw $e;
}
if ($apply) {
  unset($transaction);
}
else {
  $transaction->rollBack();
}

$log = fopen(DRUPAL_ROOT . '/../scripts-dev/regenerate_article_story_aliases.' . ($apply ? 'applied' : 'dryrun') . '.csv', 'w');
fputcsv($log, ['nid', 'result', 'old_alias', 'new_alias']);
foreach ($changed as $nid => [$old, $new]) {
  fputcsv($log, [$nid, 'changed', $old, $new]);
}
foreach ($skipped as $nid => [$old, $new]) {
  fputcsv($log, [$nid, 'skipped', $old, $new]);
}
fclose($log);
print ($apply ? 'APPLIED' : 'DRY RUN (rolled back)') . ': ' . count($nids) . ' stories at /article/<title>, ' . count($changed) . ' moved under their group, ' . count($skipped) . " skipped\n";
