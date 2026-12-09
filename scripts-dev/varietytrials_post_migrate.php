<?php

/**
 * @file
 * Post-migration fix-ups for Organic Variety Trial Reports. Idempotent.
 *
 *   ddev drush --uri=https://ddev.varietytrials.eorganic.info \
 *     php:script scripts-dev/varietytrials_post_migrate.php
 *
 * 1. D10 uid 1 becomes the D7 uid 1 account (agadmin): name, mail, timezone
 *    and password hash, read from the D7 database. The user migration skips
 *    uid 1 because the migrate destination never writes the root password.
 * 2. Administrator role, granted to the active D7 administrators that were
 *    migrated. (All three active D7 accounts held it; blocked accounts were
 *    not migrated.)
 */

use Drupal\Core\Database\Database;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

$d7 = Database::getConnection('default', 'migrate');

// 1. uid 1.
$admin = $d7->query('SELECT name, mail, pass, timezone, created FROM {users} WHERE uid = 1')->fetchObject();
$root = User::load(1);
$root->setUsername($admin->name)->setEmail($admin->mail)->set('timezone', $admin->timezone)->set('created', $admin->created);
$root->save();
// The hash is written directly: saving it through the entity would hash it
// again. D7 $S$ hashes are verified by the core phpass module.
\Drupal::database()->update('users_field_data')->fields(['pass' => $admin->pass])->condition('uid', 1)->execute();
\Drupal::entityTypeManager()->getStorage('user')->resetCache([1]);
print "uid 1 = {$admin->name}\n";

// 2. Administrator role.
if (!Role::load('administrator')) {
  Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE, 'weight' => 2])->save();
  print "role administrator created\n";
}
$uids = $d7->query("SELECT ur.uid FROM {users_roles} ur JOIN {role} r ON r.rid = ur.rid JOIN {users} u ON u.uid = ur.uid WHERE r.name = 'administrator' AND u.status = 1")->fetchCol();
foreach (User::loadMultiple($uids) as $account) {
  if (!$account->hasRole('administrator')) {
    $account->addRole('administrator');
    $account->save();
    print "administrator -> {$account->getAccountName()}\n";
  }
}
print "done\n";
