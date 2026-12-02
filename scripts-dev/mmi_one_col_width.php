<?php

/**
 * @file
 * MMI layouts: give the D7 "1 col" box its D7 width.
 *
 * A D7 paragraph_1_col is one content box, half the page wide, sitting
 * left, centre or right over a full-width background. The shared converter
 * turns it into a three-equal-column section with the box in one column, so
 * it ends up a third of the page wide and anything inside (videos above
 * all) is far smaller than on D7. Keep the three-column section but size
 * the box's column at 50% and the other two at 25%:
 *   box in column 1 -> 50 / 25 / 25
 *   box in column 2 -> 25 / 50 / 25
 *   box in column 3 -> 25 / 25 / 50
 * on desktop and tablet; phones stay full width.
 *
 * Usage: drush scr scripts-dev/mmi_one_col_width.php [apply]
 */

$apply = in_array('apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();

if (!$db->schema()->tableExists('migrate_map_mmi_paragraph_1_col')) {
  print "No mmi_paragraph_1_col map.\n";
  return;
}
$one_col_blocks = array_flip($db->query("SELECT destid1 FROM {migrate_map_mmi_paragraph_1_col} WHERE destid1 IS NOT NULL")->fetchCol());
$shapes = [
  'blb_region_col_1' => ['blb_col_3_50_25_25', [6, 3, 3]],
  'blb_region_col_2' => ['blb_col_3_25_50_25', [3, 6, 3]],
  'blb_region_col_3' => ['blb_col_3_25_25_50', [3, 3, 6]],
];

$sections = 0;
$pages = 0;
$nids = $db->query("SELECT DISTINCT entity_id FROM {node__layout_builder__layout} WHERE entity_id >= 400000 AND entity_id < 500000")->fetchCol();
foreach ($etm->getStorage('node')->loadMultiple($nids) as $node) {
  $changed = 0;
  foreach ($node->get('layout_builder__layout')->getSections() as $section) {
    if ($section->getLayoutId() !== 'bootstrap_layout_builder:blb_col_3') {
      continue;
    }
    $components = array_values($section->getComponents());
    if (count($components) !== 1) {
      continue;
    }
    $rid = $components[0]->get('configuration')['block_revision_id'] ?? NULL;
    $block = $rid ? $etm->getStorage('block_content')->loadRevision($rid) : NULL;
    $region = $components[0]->getRegion();
    if (!$block || !isset($one_col_blocks[$block->id()]) || !isset($shapes[$region])) {
      continue;
    }
    [$option, $cols] = $shapes[$region];
    $settings = $section->getLayoutSettings();
    if (($settings['breakpoints']['desktop'] ?? '') === $option) {
      continue;
    }
    $settings['breakpoints'] = [
      'desktop' => $option,
      'tablet' => $option,
      'mobile' => $settings['breakpoints']['mobile'] ?? 'blb_col_1_full_width',
    ];
    foreach (['blb_region_col_1', 'blb_region_col_2', 'blb_region_col_3'] as $i => $name) {
      $settings['layout_regions_classes'][$name] = ['col-lg-' . $cols[$i], 'col-md-' . $cols[$i], 'col-12'];
    }
    $section->setLayoutSettings($settings);
    $changed++;
  }
  if ($changed) {
    $sections += $changed;
    $pages++;
    print "node {$node->id()} ({$node->label()}): $changed section(s)\n";
    if ($apply) {
      $node->setNewRevision(FALSE);
      $node->setSyncing(TRUE);
      $node->save();
    }
  }
}
print ($apply ? 'Widened' : 'Would widen') . " $sections one-column section(s) on $pages page(s)\n";
