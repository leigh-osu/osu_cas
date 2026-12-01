<?php

/**
 * @file
 * MMI: merge migrated profiles into the agsci profile the person already has.
 *
 * The MMI profile migration creates a fresh osu_profile node per D7 MMI
 * user. People who already have an agsci profile end up with two. For each
 * such pair the agsci node is the keeper:
 *  - the MMI node's field values win: they fill the keeper's empty fields
 *    and replace the keeper's value where the two differ. Exceptions: the
 *    organization list is combined (MMI's terms are added), and the identity
 *    fields (linked account, ONID) are only ever filled, never replaced.
 *    Profiles of site administrators and architects are excluded from this:
 *    theirs are still merged, but only empty fields are filled. The same
 *    goes for a keeper a person has edited since the D10 site went live;
 *  - the keeper is assigned to the MMI domain as well;
 *  - the MMI node's group relationships move to the keeper (in place, so the
 *    placement map and membership type survive);
 *  - entity references and redirects pointing at the MMI node are repointed;
 *  - the MMI node's /people/* aliases become redirects to the keeper (an
 *    alias would hijack the keeper's canonical URL on agsci);
 *  - the profile map rows are marked ignored with no destination, so a
 *    rollback can never delete the keeper and an import will not recreate
 *    the duplicate;
 *  - the MMI node is deleted.
 *
 * Match order: same field_profile_user, same ONID, same email, same title.
 * Anything with zero or several candidates is reported and left alone.
 *
 * Usage: drush scr scripts-dev/mmi_merge_duplicate_profiles.php [apply]
 */

use Drupal\redirect\Entity\Redirect;

$apply = in_array('apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();
$nodes = $etm->getStorage('node');
$mmi_domain = 'mmi_oregonstate_edu';
$skip_fields = ['field_domain_access', 'field_domain_source', 'field_domain_all_affiliates', 'field_group_private'];
// Merged, not replaced: the keeper keeps its other departments.
$union_fields = ['field_osu_organizations'];
// Who the profile describes; an existing value is never replaced.
$identity_fields = ['field_profile_user', 'field_profile_dm_onid'];
// Accounts with these roles keep their own profile values (fill only).
$protected_roles = ['administrator', 'architect'];
// A keeper edited by a person since launch also keeps its values. Revisions
// by uid 0/1 and the scripted ONID backfill of 2026-11-06 are not edits.
$launch = strtotime('2026-08-23');
$profile_maps = ['migrate_map_mmi_profiles', 'migrate_map_mmi_profile_faculty', 'migrate_map_mmi_profile_person', 'migrate_map_mmi_profile_student', 'migrate_map_mmi_profile_employee'];

$mmi_nids = $db->query("SELECT destid1 FROM {migrate_map_mmi_profiles} WHERE destid1 IS NOT NULL")->fetchCol();
if (!$mmi_nids) {
  print "No mapped MMI profiles.\n";
  return;
}

// Every configurable entity reference field that targets nodes.
$ref_tables = [];
$efm = \Drupal::service('entity_field.manager');
foreach ($efm->getFieldMapByFieldType('entity_reference') as $entity_type => $fields) {
  $storages = $efm->getFieldStorageDefinitions($entity_type);
  foreach (array_keys($fields) as $field) {
    if (!isset($storages[$field]) || $storages[$field]->isBaseField() || $storages[$field]->getSetting('target_type') !== 'node') {
      continue;
    }
    foreach ([$entity_type . '__' . $field, $entity_type . '_revision__' . $field] as $table) {
      if ($db->schema()->tableExists($table)) {
        $ref_tables[$table] = $field . '_target_id';
      }
    }
  }
}

$candidates = function (string $sql, array $args) use ($db, $mmi_nids): array {
  return $db->query("SELECT n.nid FROM {node_field_data} n $sql AND n.type = 'osu_profile' AND n.nid NOT IN (:mmi[])", $args + [':mmi[]' => $mmi_nids])->fetchCol();
};

$merged = 0;
$unmatched = [];
foreach ($nodes->loadMultiple($mmi_nids) as $mmi) {
  if ($mmi->bundle() !== 'osu_profile') {
    continue;
  }
  $uid = (int) $mmi->get('field_profile_user')->target_id;
  $onid = strtolower(trim((string) $mmi->get('field_profile_dm_onid')->value));
  $emails = array_unique(array_filter([
    strtolower(trim((string) $mmi->get('field_profile_email')->value)),
    $uid ? strtolower((string) $mmi->get('field_profile_user')->entity?->getEmail()) : '',
    $onid ? $onid . '@oregonstate.edu' : '',
  ]));

  $found = [];
  $how = '';
  if ($uid) {
    $found = $candidates("JOIN {node__field_profile_user} u ON u.entity_id = n.nid WHERE u.field_profile_user_target_id = :v", [':v' => $uid]);
    $how = 'account';
  }
  if (!$found && $onid) {
    $found = $candidates("JOIN {node__field_profile_dm_onid} o ON o.entity_id = n.nid WHERE LOWER(o.field_profile_dm_onid_value) = :v", [':v' => $onid]);
    $how = 'ONID';
  }
  if (!$found && $emails) {
    $found = $candidates("JOIN {node__field_profile_email} e ON e.entity_id = n.nid WHERE LOWER(e.field_profile_email_value) IN (:v[])", [':v[]' => $emails]);
    $how = 'email';
  }
  if (!$found) {
    $found = $candidates("WHERE n.title = :v", [':v' => $mmi->label()]);
    $how = 'name';
  }
  if (!$found) {
    continue;
  }
  if (count($found) > 1) {
    $unmatched[] = "{$mmi->id()} {$mmi->label()}: " . count($found) . " candidates by $how (" . implode(',', $found) . ')';
    continue;
  }
  $keeper = $nodes->load(reset($found));
  $from = (int) $mmi->id();
  $to = (int) $keeper->id();

  // Fields: the MMI value wins, unless the person is an admin or architect.
  $protected = FALSE;
  foreach ([$keeper, $mmi] as $profile) {
    $account = $profile->get('field_profile_user')->entity;
    if ($account && array_intersect($protected_roles, $account->getRoles())) {
      $protected = TRUE;
    }
  }
  $why = $protected ? 'admin/architect' : '';
  $edits = (int) $db->query("SELECT COUNT(*) FROM {node_revision} WHERE nid = :n AND revision_timestamp >= :t AND revision_uid > 1 AND (revision_log IS NULL OR revision_log NOT LIKE :log)", [':n' => $to, ':t' => $launch, ':log' => 'Digital Measures ONID%'])->fetchField();
  if ($edits) {
    $protected = TRUE;
    $why = trim($why . ', edited since launch', ', ');
  }
  $filled = [];
  $replaced = [];
  $added = [];
  $kept = [];
  foreach ($mmi->getFieldDefinitions() as $name => $definition) {
    if (!str_starts_with($name, 'field_') || in_array($name, $skip_fields, TRUE) || !$keeper->hasField($name) || $mmi->get($name)->isEmpty()) {
      continue;
    }
    if ($keeper->get($name)->isEmpty()) {
      $keeper->set($name, $mmi->get($name)->getValue());
      $filled[] = substr($name, 6);
    }
    elseif ($keeper->get($name)->getValue() != $mmi->get($name)->getValue()) {
      if ($protected || in_array($name, $identity_fields, TRUE)) {
        $kept[] = substr($name, 6);
      }
      elseif (in_array($name, $union_fields, TRUE)) {
        $have = array_column($keeper->get($name)->getValue(), 'target_id');
        foreach ($mmi->get($name)->getValue() as $item) {
          if (!in_array($item['target_id'], $have)) {
            $keeper->get($name)->appendItem($item);
            $added[substr($name, 6)] = TRUE;
          }
        }
      }
      else {
        $keeper->set($name, $mmi->get($name)->getValue());
        $replaced[] = substr($name, 6);
      }
    }
  }
  $domains = array_column($keeper->get('field_domain_access')->getValue(), 'target_id');
  $add_domain = !in_array($mmi_domain, $domains, TRUE);
  if ($add_domain) {
    $keeper->get('field_domain_access')->appendItem(['target_id' => $mmi_domain]);
  }

  $rels = $etm->getStorage('group_content')->loadByProperties(['plugin_id' => 'group_node:osu_profile', 'entity_id' => $from]);
  $keeper_gids = $db->query("SELECT gid FROM {group_relationship_field_data} WHERE plugin_id = 'group_node:osu_profile' AND entity_id = :n", [':n' => $to])->fetchCol();
  $aliases = $db->query("SELECT id, alias FROM {path_alias} WHERE path = :p", [':p' => '/node/' . $from])->fetchAllKeyed();
  $redirect_ids = $db->query("SELECT rid FROM {redirect} WHERE redirect_redirect__uri IN (:u[])", [':u[]' => ['internal:/node/' . $from, 'entity:node/' . $from]])->fetchCol();
  $ref_count = 0;
  foreach ($ref_tables as $table => $column) {
    $ref_count += (int) $db->query("SELECT COUNT(*) FROM {" . $table . "} WHERE $column = :n", [':n' => $from])->fetchField();
  }

  $merged++;
  print "$from -> $to {$mmi->label()} [$how] groups " . count($rels) . ', aliases ' . count($aliases) . ', redirects ' . count($redirect_ids) . ", refs $ref_count" . ($add_domain ? ', +mmi domain' : '') . "\n";
  if ($protected) {
    print "    $why: fill only\n";
  }
  print '    filled: ' . ($filled ? implode(', ', $filled) : '-') . "\n";
  if ($replaced) {
    print '    replaced with MMI value: ' . implode(', ', $replaced) . "\n";
  }
  if ($added) {
    print '    MMI values added: ' . implode(', ', array_keys($added)) . "\n";
  }
  if ($kept) {
    print '    kept agsci value (MMI differs): ' . implode(', ', $kept) . "\n";
  }
  if (!$apply) {
    continue;
  }

  $old_title = $keeper->label();
  $keeper->setNewRevision(FALSE);
  $keeper->setSyncing(TRUE);
  $keeper->save();

  foreach ($rels as $rel) {
    if (in_array($rel->getGroupId(), $keeper_gids)) {
      $rel->delete();
      continue;
    }
    $rel->set('entity_id', $to);
    $rel->set('label', $keeper->label());
    $rel->save();
  }

  foreach ($ref_tables as $table => $column) {
    $db->update($table)->fields([$column => $to])->condition($column, $from)->execute();
  }

  foreach ($redirect_ids as $rid) {
    if ($redirect = Redirect::load($rid)) {
      $redirect->setRedirect('node/' . $to);
      $redirect->save();
    }
  }

  // Old MMI URLs (/people/...) keep working as redirects. The MMI node's
  // /directory/people/ alias is D10 pathauto output that was never public,
  // and the keeper may take that very path, so it is dropped with the node.
  foreach ($aliases as $alias) {
    if (str_starts_with($alias, '/directory/people/')) {
      continue;
    }
    $source = ltrim($alias, '/');
    $exists = $etm->getStorage('redirect')->loadByProperties(['redirect_source__path' => $source]);
    if (!$exists) {
      Redirect::create([
        'redirect_source' => ['path' => $source, 'query' => []],
        'redirect_redirect' => ['uri' => 'internal:/node/' . $to],
        'status_code' => 301,
        'language' => 'und',
      ])->save();
    }
  }

  foreach ($profile_maps as $map) {
    if ($db->schema()->tableExists($map)) {
      $db->update($map)->fields(['destid1' => NULL, 'source_row_status' => 2])->condition('destid1', $from)->execute();
    }
  }

  $mmi->delete();

  // A replaced name retitles the keeper (the title is generated from the
  // name fields). Its alias was regenerated while the MMI node still held
  // the plain one, so it got a "-0" suffix; regenerate now that it is free.
  if ($keeper->label() !== $old_title) {
    \Drupal::service('pathauto.generator')->updateEntityAlias($keeper, 'update');
    print "    retitled: $old_title -> {$keeper->label()}\n";
  }
}

foreach ($unmatched as $line) {
  print "AMBIGUOUS $line\n";
}
print ($apply ? 'Merged' : 'Would merge') . " $merged profile(s); " . count($unmatched) . " ambiguous\n";
