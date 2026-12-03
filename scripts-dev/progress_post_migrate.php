<?php

/**
 * @file
 * Post-migration fix-ups for the Progress Archive. Idempotent.
 *
 *   ddev drush --uri=https://ddev.archive.progress.oregonstate.edu \
 *     php:script scripts-dev/progress_post_migrate.php
 *
 * 1. Story bodies carry hard-coded image-style URLs
 *    (/sites/…/files/styles/260x260/public/…). The migration strips their D7
 *    security tokens, so Drupal would refuse to build them on demand; build
 *    every referenced derivative now so the web server serves it as a file.
 * 2. Remove aliases whose node was not migrated (stylesheet_overlay nodes
 *    and the retired Subscribe webform).
 */

use Drupal\image\Entity\ImageStyle;

$database = \Drupal::database();
$base = '/sites/archive.progress.oregonstate.edu/files/styles/';

// 1. Derivatives.
$columns = [
  'node__body' => 'body_value',
  'node__field_deck' => 'field_deck_value',
  'node__field_depth_description' => 'field_depth_description_value',
  'node__field_gallery_description' => 'field_gallery_description_value',
  'paragraph__field_sidebar_body' => 'field_sidebar_body_value',
  'paragraph__field_gallery_caption' => 'field_gallery_caption_value',
];
$wanted = [];
foreach ($columns as $table => $column) {
  $values = $database->select($table, 't')
    ->fields('t', [$column])
    ->condition($column, '%' . $database->escapeLike($base) . '%', 'LIKE')
    ->execute()
    ->fetchCol();
  foreach ($values as $value) {
    preg_match_all('#' . preg_quote($base, '#') . '([\w-]+)/public/([^"\'?\s<>]+)#', $value, $matches, PREG_SET_ORDER);
    foreach ($matches as $m) {
      $wanted[$m[1] . '|' . rawurldecode($m[2])] = TRUE;
    }
  }
}
$built = $present = $missing = $no_style = 0;
foreach (array_keys($wanted) as $key) {
  [$style_name, $path] = explode('|', $key, 2);
  $style = ImageStyle::load($style_name);
  if (!$style) {
    $no_style++;
    print "  no such style: $style_name ($path)\n";
    continue;
  }
  $source = 'public://' . $path;
  $derivative = $style->buildUri($source);
  if (file_exists($derivative)) {
    $present++;
  }
  elseif (!file_exists($source)) {
    $missing++;
    print "  source missing: $path\n";
  }
  elseif ($style->createDerivative($source, $derivative)) {
    $built++;
  }
  else {
    print "  failed: $style_name $path\n";
  }
}
print "derivatives: $built built, $present already present, $missing with no source file, $no_style with an unknown style\n";

// 2. Dangling node aliases.
$storage = \Drupal::entityTypeManager()->getStorage('path_alias');
$removed = 0;
foreach ($storage->loadMultiple() as $alias) {
  if (preg_match('#^/node/(\d+)$#', $alias->getPath(), $m)
    && !$database->select('node', 'n')->fields('n', ['nid'])->condition('nid', $m[1])->execute()->fetchField()) {
    print "  alias {$alias->getAlias()} -> {$alias->getPath()} removed\n";
    $alias->delete();
    $removed++;
  }
}
print "aliases: $removed dangling removed\n";
