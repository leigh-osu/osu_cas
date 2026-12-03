<?php

/**
 * @file
 * Regenerates node aliases that start with /group/.
 *
 * Until the group alias override read the group's Group Path, group content
 * was aliased from the group's entity path: /group/<id>/<title>, or
 * /group/<slug>/<title> for the few groups given an alias by hand. This runs
 * pathauto again over every node whose current alias has that shape, so each
 * takes the alias its pattern now produces. The old address becomes a redirect
 * (pathauto replaces the alias row and the redirect module records the old
 * one), so links and search results keep working.
 *
 * Pages under a menu parent take the parent's path, so nodes are handled
 * shallowest alias first and the scan repeats until nothing more changes.
 *
 * Only nodes whose alias pathauto manages are touched. Nodes are not saved:
 * no revision, no changed date, only the alias.
 *
 * The dry run performs the real work inside a database transaction and rolls
 * it back, so the log shows exactly what an apply would do, including
 * uniquified aliases.
 *
 * Writes scripts-dev/regenerate_group_aliases.<mode>.csv.
 *
 * Usage:
 *   drush scr scripts-dev/regenerate_group_aliases.php
 *   drush scr scripts-dev/regenerate_group_aliases.php -- --apply
 */

use Drupal\node\Entity\Node;
use Drupal\pathauto\PathautoState;

$apply = in_array('--apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$generator = \Drupal::service('pathauto.generator');
$alias_manager = \Drupal::service('path_alias.manager');
$node_storage = \Drupal::entityTypeManager()->getStorage('node');

$current_bad = function () use ($db): array {
  $rows = $db->query("SELECT pa.path, pa.alias FROM {path_alias} pa JOIN (SELECT path, MAX(id) AS id FROM {path_alias} WHERE status = 1 AND path LIKE '/node/%' GROUP BY path) x ON x.id = pa.id WHERE pa.alias LIKE '/group/%'")->fetchAllKeyed();
  uasort($rows, fn($a, $b) => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
  return $rows;
};

$transaction = $db->startTransaction();
$results = [];
try {
  for ($pass = 1; $pass <= 6; $pass++) {
    $changed = 0;
    foreach ($current_bad() as $path => $old_alias) {
      $nid = (int) substr($path, 6);
      $node = $node_storage->load($nid);
      if (!$node) {
        $results[$nid] ??= ['', $old_alias, '', 'skipped: node missing'];
        continue;
      }
      if ((int) $node->get('path')->pathauto !== PathautoState::CREATE) {
        $results[$nid] ??= [$node->bundle(), $old_alias, '', 'skipped: alias not managed by pathauto'];
        continue;
      }
      $generator->updateEntityAlias($node, 'bulkupdate');
      $alias_manager->cacheClear($path);
      $new_alias = $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id DESC LIMIT 1", [':p' => $path])->fetchField();
      $first_alias = $results[$nid][1] ?? $old_alias;
      if ($new_alias === $old_alias) {
        $results[$nid] ??= [$node->bundle(), $old_alias, $new_alias, 'unchanged'];
        continue;
      }
      $changed++;
      $redirected = (bool) $db->query("SELECT 1 FROM {redirect} WHERE redirect_source__path = :s AND redirect_redirect__uri IN (:a, :b)", [':s' => ltrim($first_alias, '/'), ':a' => "internal:/node/$nid", ':b' => "entity:node/$nid"])->fetchField();
      $note = str_starts_with($new_alias, '/group/') ? 'still under /group/' : 'regenerated';
      if (preg_match('/-\d+$/', $new_alias) && !preg_match('/-\d+$/', $first_alias)) {
        $note .= '; numbered to stay unique';
      }
      $results[$nid] = [$node->bundle(), $first_alias, $new_alias, $note . ($redirected ? '' : '; NO redirect from old alias')];
      $node_storage->resetCache([$nid]);
    }
    if (!$changed) {
      break;
    }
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

$log = fopen(DRUPAL_ROOT . '/../scripts-dev/regenerate_group_aliases.' . ($apply ? 'applied' : 'dryrun') . '.csv', 'w');
fputcsv($log, ['nid', 'type', 'old_alias', 'new_alias', 'result']);
$tally = [];
ksort($results);
foreach ($results as $nid => [$type, $old, $new, $note]) {
  fputcsv($log, [$nid, $type, $old, $new, $note]);
  $tally[$note] = ($tally[$note] ?? 0) + 1;
}
fclose($log);

print ($apply ? 'APPLIED' : 'DRY RUN (rolled back)') . ': ' . count($results) . " nodes, $pass pass(es)\n";
arsort($tally);
foreach ($tally as $note => $count) {
  print "  $note: $count\n";
}
