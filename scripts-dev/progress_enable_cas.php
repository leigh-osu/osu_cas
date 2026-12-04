<?php

/**
 * @file
 * Enable OSU CAS login on the Progress Archive. Idempotent.
 *
 *   drush --uri=<progress host> php:script scripts-dev/progress_enable_cas.php
 *
 * D7 (oap-archive) signed everyone in through CAS at login.oregonstate.edu:
 * the login form redirected to CAS, passwords were hidden, and accounts were
 * not created on first login (cas_user_register 0). This reproduces that:
 * the cas module with the server settings the agsci site uses, forced login
 * on the login paths, no auto-registration, and each migrated account linked
 * to its CAS username (D7 cas_user.cas_name, which equals the account name
 * for every account).
 *
 * The install account (uid 1) is not linked; it signs in with drush uli.
 */

use Drupal\user\Entity\User;

if (!\Drupal::moduleHandler()->moduleExists('cas')) {
  \Drupal::service('module_installer')->install(['cas']);
  print "cas module installed\n";
}

$settings = \Drupal::configFactory()->getEditable('cas.settings');
$settings
  ->set('login_link_enabled', TRUE)
  ->set('login_link_label', 'OSU Login')
  ->set('server.version', '2.0')
  ->set('server.protocol', 'https')
  ->set('server.hostname', 'login.oregonstate.edu')
  ->set('server.port', 443)
  ->set('server.path', '/cas')
  ->set('server.verify', 0)
  ->set('forced_login.enabled', TRUE)
  ->set('forced_login.paths', ['id' => 'request_path', 'negate' => FALSE, 'pages' => "/user/login\r\n/login\r\n/admin"])
  ->set('user_accounts.prevent_normal_login', TRUE)
  ->set('user_accounts.auto_register', FALSE)
  ->set('user_accounts.restrict_password_management', TRUE)
  ->set('user_accounts.restrict_email_management', TRUE)
  ->set('logout.cas_logout', TRUE)
  ->save();
print "cas.settings saved\n";

$authmap = \Drupal::service('externalauth.authmap');
$linked = 0;
$uids = \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('uid', 1, '>')->execute();
foreach (User::loadMultiple($uids) as $account) {
  if ($authmap->get($account->id(), 'cas') === FALSE) {
    $authmap->save($account, 'cas', $account->getAccountName());
    $linked++;
  }
}
print "accounts linked to CAS: $linked new, " . count($uids) . " total\n";
print "done\n";
