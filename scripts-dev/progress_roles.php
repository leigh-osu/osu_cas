<?php

/**
 * @file
 * Give the Progress Archive its administrator role. Idempotent.
 *
 *   drush --uri=<progress host> php:script scripts-dev/progress_roles.php
 *
 * The site was built on the minimal profile, which has no roles beyond
 * anonymous and authenticated, and the user migration did not carry D7 role
 * assignments -- so nobody who signs in gets the admin toolbar. This creates
 * the administrator role (all permissions) and grants it to the migrated
 * accounts that held "administrator" on D7 (oap-archive users_roles, rid 6).
 * D7's manager, architect and author roles are not recreated: the archive is
 * not being edited day to day.
 */

use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

if (!Role::load('administrator')) {
  Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE, 'weight' => 2])->save();
  print "role administrator created\n";
}

// D7 administrators, less ext_dpla and cws_dpla (not migrated), plus
// griffisa (architect on D7; made an administrator at Roger's request,
// 2026-12-03).
$d7_administrators = ['mayjorb', 'zimmermk', 'hilltant', 'simmonse', 'alexajen', 'leighr', 'griffisa'];
foreach ($d7_administrators as $name) {
  $accounts = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name]);
  $account = reset($accounts);
  if (!$account instanceof User) {
    print "no account $name\n";
    continue;
  }
  if (!$account->hasRole('administrator')) {
    $account->addRole('administrator');
    $account->save();
    print "administrator -> $name" . ($account->isActive() ? '' : ' (account is blocked)') . "\n";
  }
}
print "done\n";
