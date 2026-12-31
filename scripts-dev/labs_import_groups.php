<?php

/**
 * @file
 * Labs move, step 1: the three lab groups.
 *
 * Creates one basic_group per lab from the D7 Labs site (Ecohydrology, Bionaz
 * Lab, Garcia Lab), assigned to the lab's domain record and parented to its
 * home department. The domain records must exist first (config:
 * domain.record.<id>). Group saves create the group menu automatically.
 *
 * For each lab it also:
 *  - sets the PI's existing profile as site coordinator,
 *  - adds the PI as a member with the Content Author group role and grants
 *    the group_content_author site role (two separate assignments), when the
 *    PI has an account; reported when not,
 *  - adds the account given with --admin as a member with the Content Author
 *    and Admin group roles.
 *
 * The group gets no URL alias of its own, and the owner (uid 1) is not left
 * as a member.
 *
 * Safe to rerun: a lab whose group exists (matched on Group Path, then on the
 * map table) is left as it is and only missing memberships are added.
 * Every entity created is recorded in labs_import_map, which later steps and
 * the rollback use.
 *
 * Dry run by default (reads only).
 *
 * Usage:
 *   drush scr scripts-dev/labs_import_groups.php
 *   drush scr scripts-dev/labs_import_groups.php -- --apply --admin=112
 *   drush scr scripts-dev/labs_import_groups.php -- --apply --lab=bionaz
 */

use Drupal\user\Entity\User;

$apply = in_array('--apply', $extra ?? [], TRUE);
$only = NULL;
$admin_uid = NULL;
foreach ($extra ?? [] as $arg) {
  if (str_starts_with($arg, '--lab=')) {
    $only = substr($arg, 6);
  }
  if (str_starts_with($arg, '--admin=')) {
    $admin_uid = (int) substr($arg, 8);
  }
}

$labs = [
  'ecohydrology' => [
    'd7_domain' => 5,
    'domain' => 'ecohydrology_oregonstate_edu',
    'label' => 'Ecohydrology Lab',
    'short' => 'Ecohydrology',
    'path' => 'ecohydrology',
    'parent' => 167216,
    'pi_mail' => 'carlos.ochoa@oregonstate.edu',
    'footer' => '<p><a href="https://anrs.oregonstate.edu">Department of Animal and Rangeland Sciences</a><br>Oregon State University</p>',
  ],
  'bionaz' => [
    'd7_domain' => 6,
    'domain' => 'bionaz_anrs_oregonstate_edu',
    'label' => 'Bionaz Lab',
    'short' => 'Bionaz Lab',
    'path' => 'bionaz-lab',
    'parent' => 167216,
    'pi_mail' => 'massimo.bionaz@oregonstate.edu',
    'footer' => '<p><a href="https://anrs.oregonstate.edu">Department of Animal and Rangeland Sciences</a><br>Oregon State University</p>',
  ],
  'garcia' => [
    'd7_domain' => 7,
    'domain' => 'garcia_fw_oregonstate_edu',
    'label' => 'Garcia Lab',
    'short' => 'Garcia Lab',
    'path' => 'garcia-lab',
    'parent' => 11895,
    'pi_mail' => 'tiffany.garcia@oregonstate.edu',
    'footer' => '<p><a href="https://fwcs.oregonstate.edu">Department of Fisheries, Wildlife, and Conservation Sciences</a><br>Oregon State University</p>',
  ],
];

// Same content types and vocabularies as the lab groups already on the
// platform, less the types no lab here uses.
$content_types = ['page', 'story', 'project', 'publications', 'osu_profile'];
$vocabularies = [
  'osu_organization', 'faculty_expertise', 'functional_groups',
  'profile_subgroups', 'publisher', 'type', 'cas_impact_areas', 'unit',
  'story_tags', 'publication_type', 'publication_authors',
  'publication_keywords',
];

$etm = \Drupal::entityTypeManager();
$db = \Drupal::database();
$groups = $etm->getStorage('group');
$say = function (string $line) {
  echo $line, "\n";
};
$say($apply ? '== APPLY ==' : '== DRY RUN (nothing is written) ==');

if ($apply && !$db->schema()->tableExists('labs_import_map')) {
  $db->schema()->createTable('labs_import_map', [
    'description' => 'D7 Labs site to D10 entity map for the lab import scripts.',
    'fields' => [
      'lab' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
      'd7_type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
      'd7_id' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
      'entity_type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
      'entity_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
      'd7_changed' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      'created_here' => ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 1],
    ],
    'primary key' => ['lab', 'd7_type', 'd7_id', 'entity_type'],
    'indexes' => ['entity' => ['entity_type', 'entity_id']],
  ]);
  $say('created table labs_import_map');
}
$has_map = $db->schema()->tableExists('labs_import_map');
$map = function (string $lab, string $d7_type, string $d7_id, string $entity_type, int $entity_id) use ($db) {
  $db->merge('labs_import_map')
    ->keys(['lab' => $lab, 'd7_type' => $d7_type, 'd7_id' => $d7_id, 'entity_type' => $entity_type])
    ->fields(['entity_id' => $entity_id, 'created_here' => 1])
    ->execute();
};

$admin = $admin_uid ? User::load($admin_uid) : NULL;
if ($admin_uid && !$admin) {
  $say("STOP: no account with uid $admin_uid");
  return;
}

foreach ($labs as $key => $lab) {
  if ($only && $only !== $key) {
    continue;
  }
  $say("\n--- $key: {$lab['label']}");

  if (!$etm->getStorage('domain')->load($lab['domain'])) {
    $say("  SKIP: domain record {$lab['domain']} does not exist here; import the domain config first");
    continue;
  }
  if (!$groups->load($lab['parent'])) {
    $say("  SKIP: parent group {$lab['parent']} not found");
    continue;
  }

  // The PI: account by email, profile by its user reference, then by email.
  $pi = current($etm->getStorage('user')->loadByProperties(['mail' => $lab['pi_mail']])) ?: NULL;
  $profile_ids = [];
  if ($pi) {
    $profile_ids = $etm->getStorage('node')->getQuery()->accessCheck(FALSE)
      ->condition('type', 'osu_profile')->condition('field_profile_user', $pi->id())->execute();
  }
  if (!$profile_ids) {
    $profile_ids = $etm->getStorage('node')->getQuery()->accessCheck(FALSE)
      ->condition('type', 'osu_profile')->condition('field_profile_email', $lab['pi_mail'])->execute();
  }
  $profile_id = $profile_ids ? (int) min($profile_ids) : NULL;
  $say('  PI account: ' . ($pi ? "uid {$pi->id()} ({$pi->getAccountName()})" : "none for {$lab['pi_mail']} (membership and site role skipped)"));
  $say('  PI profile: ' . ($profile_id ? "node $profile_id" . (count($profile_ids) > 1 ? ' (first of ' . count($profile_ids) . ')' : '') : 'none found (site coordinator left empty)'));

  // The group: by Group Path, then by the map table.
  $ids = $groups->getQuery()->accessCheck(FALSE)->condition('type', 'basic_group')
    ->condition('field_group_path', $lab['path'])->execute();
  if (!$ids && $has_map) {
    $ids = $db->select('labs_import_map', 'm')->fields('m', ['entity_id'])
      ->condition('lab', $key)->condition('d7_type', 'domain')->condition('entity_type', 'group')
      ->execute()->fetchCol();
  }
  $group = $ids ? $groups->load(reset($ids)) : NULL;

  if ($group) {
    $say("  group exists: {$group->id()} \"{$group->label()}\" (left as it is)");
  }
  else {
    $alias_taken = $db->select('path_alias', 'p')->fields('p', ['path'])
      ->condition('alias', '/' . $lab['path'])->execute()->fetchField();
    if ($alias_taken) {
      $say("  SKIP: /{$lab['path']} is already an alias of $alias_taken");
      continue;
    }
    $say("  create group \"{$lab['label']}\": path {$lab['path']}, domain {$lab['domain']}, parent {$lab['parent']}");
    if ($apply) {
      $group = $groups->create([
        'type' => 'basic_group',
        'label' => $lab['label'],
        'uid' => 1,
        'status' => 1,
        'field_group_short_name' => $lab['short'],
        'field_group_path' => $lab['path'],
        'field_group_parent' => $lab['parent'],
        'field_domain_access' => [$lab['domain']],
        'field_domain_source' => $lab['domain'],
        'field_domain_all_affiliates' => 0,
        'field_group_access' => 0,
        'field_hide_global_navigation' => 1,
        'field_group_email' => $lab['pi_mail'],
        'field_group_footer_col4' => ['value' => $lab['footer'], 'format' => 'full_html'],
        'field_group_content_types' => $content_types,
        'field_group_vocabularies' => $vocabularies,
        'field_site_coordinators' => $profile_id ? [$profile_id] : [],
        // No alias for the group itself: the Group Path alias belongs to the
        // home page node, as on the other lab groups, and Pathauto would
        // otherwise take it from the label (/bionaz-lab, /garcia-lab).
        'path' => ['alias' => '', 'pathauto' => 0],
      ]);
      $group->save();
      // The group type makes the owner (uid 1) a member with the Admin
      // role. The other lab groups have no such member; take it out.
      $owner = User::load(1);
      if ($owner && (!$admin || (int) $admin->id() !== 1) && $group->getMember($owner)) {
        $group->removeMember($owner);
      }
      $map($key, 'domain', (string) $lab['d7_domain'], 'group', (int) $group->id());
      $say("  created group {$group->id()}");
    }
  }

  if (!$group) {
    continue;
  }

  // The group menu is created with the group; record it.
  $menus = $etm->getStorage('group_content')->loadByProperties(['gid' => $group->id(), 'plugin_id' => 'group_content_menu:group']);
  if ($menus) {
    $menu = reset($menus)->getEntity();
    $say("  group menu: {$menu->id()}");
    if ($apply) {
      $map($key, 'menu', "menu-$key", 'group_content_menu', (int) $menu->id());
    }
  }
  else {
    $say('  WARNING: the group has no menu');
  }

  // Memberships. Roles are only added, never taken away.
  $members = [];
  if ($pi) {
    $members[] = [$pi, ['basic_group-content_author'], TRUE];
  }
  if ($admin) {
    $members[] = [$admin, ['basic_group-content_author', 'basic_group-admin'], FALSE];
  }
  foreach ($members as [$account, $roles, $site_role]) {
    $membership = $group->getMember($account);
    if (!$membership) {
      $say("  add member uid {$account->id()} with " . implode(', ', $roles));
      if ($apply) {
        $group->addMember($account, ['group_roles' => $roles]);
      }
    }
    else {
      $relationship = $membership->getGroupRelationship();
      $have = array_column($relationship->get('group_roles')->getValue(), 'target_id');
      $missing = array_diff($roles, $have);
      if ($missing) {
        $say("  member uid {$account->id()}: add " . implode(', ', $missing));
        if ($apply) {
          $relationship->set('group_roles', array_merge($have, $missing))->save();
        }
      }
      else {
        $say("  member uid {$account->id()}: already set");
      }
    }
    if ($site_role && !$account->hasRole('group_content_author')) {
      $say("  grant site role group_content_author to uid {$account->id()}");
      if ($apply) {
        $account->addRole('group_content_author');
        $account->save();
      }
    }
  }
}

$say($apply ? "\nDone." : "\nDry run only. Rerun with -- --apply to write.");
