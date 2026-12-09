<?php

/**
 * @file
 * Post-migration fix-ups for Bean IPM. Idempotent.
 *
 *   ddev drush --uri=https://ddev.beanipm.pbgworks.org \
 *     php:script scripts-dev/beanipm_post_migrate.php
 *
 * 1. D10 uid 1 becomes the D7 uid 1 account (agadmin): name, mail, timezone
 *    and password hash, read from the D7 database. The user migration skips
 *    uid 1 because the migrate destination never writes the root password.
 * 2. Image paragraphs: the back-reference to the page that holds each one
 *    (parent_id / parent_type / parent_field_name), where the migration left
 *    it empty.
 * 3. Checks: counts against the D7 source, files on disk, aliases.
 */

use Drupal\Core\Database\Database;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;

$d7 = Database::getConnection('default', 'migrate');
$db = \Drupal::database();

// 1. uid 1.
$admin = $d7->query('SELECT name, mail, pass, timezone, created FROM {users} WHERE uid = 1')->fetchObject();
$root = User::load(1);
$root->setUsername($admin->name)->setEmail($admin->mail)->set('timezone', $admin->timezone)->set('created', $admin->created);
$root->save();
// The hash is written directly: saving it through the entity would hash it
// again. D7 $S$ hashes are verified by the core phpass module.
$db->update('users_field_data')->fields(['pass' => $admin->pass])->condition('uid', 1)->execute();
\Drupal::entityTypeManager()->getStorage('user')->resetCache([1]);
print "uid 1 = {$admin->name}\n";

// 2. Paragraph parents.
$fixed = 0;
foreach (Node::loadMultiple() as $node) {
  foreach ($node->get('field_images')->referencedEntities() as $paragraph) {
    if ((string) $paragraph->get('parent_id')->value !== (string) $node->id() || $paragraph->get('parent_field_name')->value !== 'field_images') {
      $paragraph->setParentEntity($node, 'field_images');
      $paragraph->setNewRevision(FALSE);
      $paragraph->save();
      $fixed++;
    }
  }
}
print "paragraph parents set: $fixed\n";

// 3. Checks.
$count = fn(string $entity_type) => (int) \Drupal::entityQuery($entity_type)->accessCheck(FALSE)->count()->execute();
$checks = [
  'pages' => [$count('node'), (int) $d7->query("SELECT COUNT(*) FROM {node} WHERE type = 'page'")->fetchField()],
  'terms' => [$count('taxonomy_term'), (int) $d7->query('SELECT COUNT(*) FROM {taxonomy_term_data}')->fetchField()],
  'image items' => [$count('paragraph'), (int) $d7->query('SELECT COUNT(*) FROM {field_collection_item}')->fetchField()],
  'image items on pages' => [(int) $db->query('SELECT COUNT(*) FROM {node__field_images}')->fetchField(), (int) $d7->query('SELECT COUNT(*) FROM {field_data_field_images}')->fetchField()],
  'pictures' => [(int) $db->query('SELECT COUNT(*) FROM {paragraph__field_picture}')->fetchField(), (int) $d7->query('SELECT COUNT(*) FROM {field_data_field_picture}')->fetchField()],
  'captions' => [(int) $db->query('SELECT COUNT(*) FROM {paragraph__field_caption}')->fetchField(), (int) $d7->query('SELECT COUNT(*) FROM {field_data_field_caption}')->fetchField()],
  'links' => [(int) $db->query('SELECT COUNT(*) FROM {paragraph__field_link}')->fetchField(), (int) $d7->query('SELECT COUNT(*) FROM {field_data_field_link}')->fetchField()],
  'files' => [$count('file'), (int) $d7->query('SELECT COUNT(DISTINCT field_picture_fid) FROM {field_data_field_picture}')->fetchField()],
  'aliases' => [$count('path_alias'), (int) $d7->query("SELECT COUNT(*) FROM {url_alias} WHERE source LIKE 'node/%' OR source LIKE 'taxonomy/term/%'")->fetchField()],
  'active users' => [$count('user') - 1, (int) $d7->query('SELECT COUNT(*) FROM {users} WHERE status = 1')->fetchField()],
];
foreach (['body', 'field_secondary_title', 'field_symptoms_text', 'field_factors_favoring', 'field_diagnostics', 'field_authors', 'field_photo_credits', 'field_bean_types', 'field_diseases', 'field_symptoms', 'field_management'] as $name) {
  $checks[$name] = [(int) $db->query("SELECT COUNT(*) FROM {node__$name}")->fetchField(), (int) $d7->query("SELECT COUNT(*) FROM {field_data_$name}")->fetchField()];
}
$bad = 0;
foreach ($checks as $label => [$d10, $source]) {
  $ok = $d10 === $source;
  $bad += (int) !$ok;
  printf("%-22s D10 %4d  D7 %4d  %s\n", $label, $d10, $source, $ok ? 'ok' : 'MISMATCH');
}
$missing = 0;
foreach (\Drupal::entityTypeManager()->getStorage('file')->loadMultiple() as $file) {
  if (!file_exists($file->getFileUri())) {
    $missing++;
    print "missing on disk: {$file->getFileUri()}\n";
  }
}
print "files missing on disk: $missing\n";
print $bad || $missing ? "CHECKS FAILED\n" : "done\n";
