<?php

/**
 * @file
 * Regenerates every pathauto-managed alias of group-placed nodes.
 *
 * Companion to regenerate_group_aliases.php, which only looks at aliases that
 * start with /group/. This one runs pathauto over every node that is in a
 * group and whose alias pathauto manages, so that each one follows the current
 * rules (group path first, menu parent for nested pages, /article/ for
 * stories).
 * Migrated content, whose aliases pathauto does not manage, is not touched,
 * and neither are the types addressed site-wide (profiles, feeds,
 * publications, funding opportunities, weather, careers): the group rules do
 * not apply to them, and their own patterns are not this script's business.
 *
 * Old addresses become redirects. Nodes are not saved. The dry run does the
 * real work in a transaction and rolls it back.
 *
 * Writes scripts-dev/regenerate_managed_group_aliases.<mode>.csv (changed
 * nodes only).
 *
 * Usage:
 *   drush scr scripts-dev/regenerate_managed_group_aliases.php
 *   drush scr scripts-dev/regenerate_managed_group_aliases.php -- --apply
 */

use Drupal\pathauto\PathautoState;

$apply = in_array('--apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$generator = \Drupal::service('pathauto.generator');
$node_storage = \Drupal::entityTypeManager()->getStorage('node');

// Two plain queries, not a join: key_value names are strings and node ids are
// integers, and joining across the two made MySQL scan instead of seek.
$managed = array_flip($db->query("SELECT name FROM {key_value} WHERE collection = :c AND value <> :off", [':c' => 'pathauto_state.node', ':off' => 'i:0;'])->fetchCol());
$nids = array_values(array_filter(
  $db->query("SELECT DISTINCT entity_id FROM {group_relationship_field_data} WHERE plugin_id LIKE 'group_node:%' ORDER BY entity_id")->fetchCol(),
  fn($nid) => isset($managed[$nid])
));
$site_wide = ['osu_profile', 'feed'];
\Drupal::moduleHandler()->alter('osu_groups_site_wide_path_bundles', $site_wide);
$alias_of = fn($nid) => $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id DESC LIMIT 1", [':p' => "/node/$nid"])->fetchField();

$transaction = $db->startTransaction();
$changed = [];
$checked = 0;
try {
  foreach (array_chunk($nids, 200) as $chunk) {
    foreach ($node_storage->loadMultiple($chunk) as $nid => $node) {
      if (in_array($node->bundle(), $site_wide, TRUE) || (int) $node->get('path')->pathauto !== PathautoState::CREATE) {
        continue;
      }
      $checked++;
      $old = $alias_of($nid);
      $generator->updateEntityAlias($node, 'bulkupdate');
      $new = $alias_of($nid);
      if ($new !== $old) {
        $changed[$nid] = [$node->bundle(), $old, $new];
      }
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

$log = fopen(DRUPAL_ROOT . '/../scripts-dev/regenerate_managed_group_aliases.' . ($apply ? 'applied' : 'dryrun') . '.csv', 'w');
fputcsv($log, ['nid', 'type', 'old_alias', 'new_alias']);
$tally = [];
foreach ($changed as $nid => [$type, $old, $new]) {
  fputcsv($log, [$nid, $type, $old, $new]);
  $tally[$type] = ($tally[$type] ?? 0) + 1;
}
fclose($log);
print ($apply ? 'APPLIED' : 'DRY RUN (rolled back)') . ": $checked nodes checked, " . count($changed) . " aliases changed\n";
arsort($tally);
foreach ($tally as $type => $count) {
  print "  $type: $count\n";
}
