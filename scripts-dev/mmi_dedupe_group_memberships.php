<?php

/**
 * @file
 * MMI: one membership per user per group.
 *
 * Creating a group gives its owner a membership, and mmi_user_memberships
 * then migrates the same person's D7 OG membership into the same group. The
 * user ends up with two membership rows (the D7 admin account, mapped to
 * uid 1, in seven groups) and every group list shows the group twice.
 *
 * For each doubled pair in an MMI group: keep the migrated membership (the
 * one the mmi_user_memberships map points at, else the oldest), add the
 * other rows' group roles to it, delete the others.
 *
 * Usage: drush scr scripts-dev/mmi_dedupe_group_memberships.php [apply]
 */

$apply = in_array('apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$storage = \Drupal::entityTypeManager()->getStorage('group_content');

$gids = $db->query("SELECT destid1 FROM {migrate_map_mmi_node_og_group} WHERE destid1 IS NOT NULL")->fetchCol();
if (!$gids) {
  print "No mapped MMI groups.\n";
  return;
}
$mapped = $db->schema()->tableExists('migrate_map_mmi_user_memberships')
  ? $db->query("SELECT destid1 FROM {migrate_map_mmi_user_memberships} WHERE destid1 IS NOT NULL")->fetchCol()
  : [];

$pairs = $db->query("SELECT gid, entity_id, GROUP_CONCAT(id ORDER BY id) ids FROM {group_relationship_field_data} WHERE plugin_id = 'group_membership' AND gid IN (:g[]) GROUP BY gid, entity_id HAVING COUNT(*) > 1", [':g[]' => $gids])->fetchAll();

$fixed = 0;
foreach ($pairs as $pair) {
  $ids = explode(',', $pair->ids);
  $keep_id = current(array_intersect($ids, $mapped)) ?: reset($ids);
  $rels = $storage->loadMultiple($ids);
  $keep = $rels[$keep_id];
  $roles = array_column($keep->get('group_roles')->getValue(), 'target_id');
  $before = $roles;
  foreach ($rels as $id => $rel) {
    if ($id != $keep_id) {
      $roles = array_unique(array_merge($roles, array_column($rel->get('group_roles')->getValue(), 'target_id')));
    }
  }
  $fixed++;
  print "group {$pair->gid} ({$keep->getGroup()->label()}) user {$pair->entity_id}: keep $keep_id, drop " . implode(',', array_diff($ids, [$keep_id])) . ', roles ' . implode('+', $roles) . "\n";
  if (!$apply) {
    continue;
  }
  if ($roles != $before) {
    $keep->set('group_roles', array_map(fn($role) => ['target_id' => $role], array_values($roles)));
    $keep->save();
  }
  foreach ($rels as $id => $rel) {
    if ($id != $keep_id) {
      $rel->delete();
    }
  }
}
print ($apply ? 'Fixed' : 'Would fix') . " $fixed doubled membership(s)\n";
