<?php

/**
 * @file
 * Redirects for MMI D7 paths that were Views pages or a since-replaced page.
 *
 * The D7 people listings (view mmi_people), the news archive (view mmi_news)
 * and /centers-excellence have no
 * migrated counterpart at the same path: editors rebuilt them as pages under
 * /mmi/... on D10. This adds a 301 from each old path to its new page.
 *
 * Idempotent: a source path that already has a redirect is left alone.
 * Dry run by default.
 *
 *   drush scr scripts-dev/mmi_legacy_view_redirects.php
 *   drush scr scripts-dev/mmi_legacy_view_redirects.php -- apply
 */

use Drupal\redirect\Entity\Redirect;

$apply = in_array('apply', $extra ?? [], TRUE);

// Old D7 path => alias of the D10 page that replaced it.
$map = [
  'people/pi' => '/mmi/our-people/directory-principal-investigators',
  'people/admin-staff' => '/mmi/our-people/directory-administrative-staff',
  'people/graduate-student' => '/mmi/our-people/directory-graduate-students',
  'people/research-staff' => '/mmi/our-people/directory-research-staff',
  'centers-excellence' => '/mmi/research/centers-excellence',
  'mmi-news-archive' => '/mmi/about/mmi-news-archive',
];

$alias_manager = \Drupal::service('path_alias.manager');
$storage = \Drupal::entityTypeManager()->getStorage('redirect');
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$db = \Drupal::database();
$created = 0;

foreach ($map as $source => $alias) {
  $path = $alias_manager->getPathByAlias($alias);
  if (!preg_match('#^/node/(\d+)$#', $path, $m)) {
    print "SKIP $source: target alias $alias does not resolve to a node\n";
    continue;
  }
  $node = $node_storage->load($m[1]);
  if (!$node || !$node->isPublished()) {
    print "SKIP $source: target node {$m[1]} missing or unpublished\n";
    continue;
  }
  if ($storage->loadByProperties(['redirect_source__path' => $source])) {
    print "exists $source\n";
    continue;
  }
  if ($db->query('SELECT 1 FROM {path_alias} WHERE alias = :a', [':a' => "/$source"])->fetchField()) {
    print "SKIP $source: an alias already uses this path\n";
    continue;
  }
  print ($apply ? 'create' : 'would create') . " $source -> $path ($alias, \"{$node->label()}\")\n";
  if ($apply) {
    $redirect = Redirect::create();
    $redirect->setSource($source);
    $redirect->setRedirect(ltrim($path, '/'));
    $redirect->setStatusCode(301);
    $redirect->setLanguage('und');
    $redirect->save();
    $created++;
  }
}
print $apply ? "Created $created redirect(s)\n" : "Dry run; pass 'apply' to write\n";
