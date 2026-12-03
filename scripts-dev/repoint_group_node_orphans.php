<?php

/**
 * @file
 * Repoints aliases and redirects that still target D7 group nodes.
 *
 * In D7 a group was a node, addressed at /group/<slug>. The migration turned
 * each one into a Group entity with the same id and did not keep the node, but
 * it did carry over the node's aliases and redirects, which now resolve to a
 * node that does not exist (404).
 *
 * For every alias or redirect whose target is /node/<id> where no such node
 * exists and <id> is a group:
 *   - an alias becomes a redirect from the same address (an alias cannot be
 *     moved onto the home page: the newest alias of a node is the one Drupal
 *     prints, so the home page would start calling itself /group/<slug>);
 *   - a redirect has its target changed.
 * The new target is the group's home page (field_group_home_page) when that
 * node exists, otherwise the group itself (/group/<id>).
 *
 * Anything whose source address is already a live alias, or already has
 * another redirect, is removed instead of repointed: the address works.
 *
 * Dry run by default. Writes a log to
 * scripts-dev/repoint_group_node_orphans.<mode>.csv.
 *
 * Usage:
 *   drush scr scripts-dev/repoint_group_node_orphans.php
 *   drush scr scripts-dev/repoint_group_node_orphans.php -- --apply
 */

use Drupal\redirect\Entity\Redirect;

$apply = in_array('--apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$manager = \Drupal::entityTypeManager();
$status_code = \Drupal::config('redirect.settings')->get('default_status_code') ?: 301;

$group_ids = array_flip($db->query("SELECT id FROM {groups}")->fetchCol());
$node_ids = array_flip($db->query("SELECT nid FROM {node}")->fetchCol());
$home = $db->query("SELECT entity_id, field_group_home_page_target_id FROM {group__field_group_home_page} WHERE deleted = 0")->fetchAllKeyed();
$live_alias = array_flip($db->query("SELECT pa.alias FROM {path_alias} pa WHERE pa.status = 1 AND (pa.path NOT LIKE '/node/%' OR SUBSTRING(pa.path, 7) IN (SELECT nid FROM {node}))")->fetchCol());

$target_for = function (int $gid) use ($home, $node_ids): string {
  $nid = $home[$gid] ?? NULL;
  return $nid && isset($node_ids[$nid]) ? "internal:/node/$nid" : "internal:/group/$gid";
};

$log = fopen(DRUPAL_ROOT . '/../scripts-dev/repoint_group_node_orphans.' . ($apply ? 'applied' : 'dryrun') . '.csv', 'w');
fputcsv($log, ['kind', 'id', 'address', 'group_id', 'action', 'new_target']);
$tally = [];
$note = function (string $kind, $id, string $address, int $gid, string $action, string $target = '') use ($log, &$tally) {
  fputcsv($log, [$kind, $id, $address, $gid, $action, $target]);
  $tally["$kind: $action"] = ($tally["$kind: $action"] ?? 0) + 1;
};

// Redirects first, so the alias pass sees the final set of redirect sources.
$redirect_storage = $manager->getStorage('redirect');
$sources = [];
foreach ($db->query("SELECT rid, redirect_source__path AS source, redirect_redirect__uri AS uri FROM {redirect} ORDER BY rid") as $row) {
  $sources[$row->source][] = (int) $row->rid;
}
foreach ($db->query("SELECT rid, redirect_source__path AS source, redirect_redirect__uri AS uri FROM {redirect} WHERE redirect_redirect__uri LIKE 'internal:/node/%' OR redirect_redirect__uri LIKE 'entity:node/%' ORDER BY rid") as $row) {
  if (!preg_match('#node/(\d+)$#', $row->uri, $m) || isset($node_ids[$m[1]]) || !isset($group_ids[$m[1]])) {
    continue;
  }
  $gid = (int) $m[1];
  $target = $target_for($gid);
  if (isset($live_alias['/' . $row->source])) {
    $note('redirect', $row->rid, $row->source, $gid, 'removed: address is a live alias');
    if ($apply) {
      $redirect_storage->load($row->rid)?->delete();
    }
    continue;
  }
  $note('redirect', $row->rid, $row->source, $gid, 'repointed', $target);
  if ($apply) {
    $redirect = $redirect_storage->load($row->rid);
    $redirect->setRedirect(substr($target, strlen('internal:')));
    $redirect->save();
  }
}

$alias_storage = $manager->getStorage('path_alias');
foreach ($db->query("SELECT id, path, alias, langcode FROM {path_alias} WHERE path LIKE '/node/%' ORDER BY id") as $row) {
  if (!preg_match('#^/node/(\d+)$#', $row->path, $m) || isset($node_ids[$m[1]]) || !isset($group_ids[$m[1]])) {
    continue;
  }
  $gid = (int) $m[1];
  $source = ltrim($row->alias, '/');
  $target = $target_for($gid);
  if (isset($sources[$source])) {
    $note('alias', $row->id, $row->alias, $gid, 'removed: a redirect already covers the address');
  }
  else {
    $note('alias', $row->id, $row->alias, $gid, 'became a redirect', $target);
    if ($apply) {
      $redirect = Redirect::create();
      $redirect->setSource($source);
      $redirect->setRedirect(substr($target, strlen('internal:')));
      $redirect->setLanguage($row->langcode);
      $redirect->setStatusCode($status_code);
      $redirect->save();
    }
    $sources[$source][] = 0;
  }
  if ($apply) {
    $alias_storage->load($row->id)?->delete();
  }
}
fclose($log);

ksort($tally);
print ($apply ? 'APPLIED' : 'DRY RUN') . "\n";
foreach ($tally as $what => $count) {
  print "  $what: $count\n";
}
