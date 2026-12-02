<?php

/**
 * @file
 * MMI content: every button uses the dark CAS button.
 *
 * D7 MMI buttons carry Bootstrap 2 and larch palette classes (btn-primary,
 * btn-secondary, btn-stratosphere, color-active, btn-large). The agsci
 * normalizer turns those into the two CAS looks; MMI uses one look, so the
 * result is forced to "btn cas-button-dark" everywhere: text fields of the
 * inline blocks in MMI layouts, and text fields on the MMI nodes themselves.
 *
 * Usage: drush scr scripts-dev/mmi_dark_buttons.php [apply]
 */

use Drupal\osu_migrations_cas\Plugin\migrate\process\CasLarchInlineClasses;

if (!class_exists(CasLarchInlineClasses::class)) {
  print "osu_migrations_cas is not available; nothing done.\n";
  return;
}

$apply = in_array('apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();
$text_types = ['text_long', 'text_with_summary', 'text'];

$darken = function ($entity) use ($text_types): int {
  $buttons = 0;
  foreach ($entity->getFieldDefinitions() as $name => $definition) {
    if (!in_array($definition->getType(), $text_types, TRUE)) {
      continue;
    }
    foreach ($entity->get($name) as $item) {
      $old = (string) $item->value;
      if (stripos($old, 'btn') === FALSE) {
        continue;
      }
      $new = CasLarchInlineClasses::normalizeButtons($old);
      $new = preg_replace('~\bcas-button-light\b~', 'cas-button-dark', $new);
      if ($new !== $old) {
        $buttons += preg_match_all('~\bcas-button-dark\b~', $new);
        $item->value = $new;
      }
    }
  }
  return $buttons;
};

$blocks = 0;
$nodes = 0;
$total = 0;
$seen = [];
$nids = $db->query("SELECT nid FROM {node} WHERE nid >= 400000 AND nid < 500000")->fetchCol();
foreach (array_chunk($nids, 100) as $chunk) {
  foreach ($etm->getStorage('node')->loadMultiple($chunk) as $node) {
    if ($count = $darken($node)) {
      $nodes++;
      $total += $count;
      print "node {$node->id()} ({$node->label()}): $count button(s)\n";
      if ($apply) {
        $node->setNewRevision(FALSE);
        $node->setSyncing(TRUE);
        $node->save();
      }
    }
    if (!$node->hasField('layout_builder__layout')) {
      continue;
    }
    foreach ($node->get('layout_builder__layout')->getSections() as $section) {
      foreach ($section->getComponents() as $component) {
        $rid = $component->get('configuration')['block_revision_id'] ?? NULL;
        if (!$rid || isset($seen[$rid]) || !($block = $etm->getStorage('block_content')->loadRevision($rid))) {
          continue;
        }
        $seen[$rid] = TRUE;
        if ($count = $darken($block)) {
          $blocks++;
          $total += $count;
          print "node {$node->id()} ({$node->label()}) block {$block->id()}: $count button(s)\n";
          if ($apply) {
            $block->setNewRevision(FALSE);
            $block->save();
          }
        }
      }
    }
  }
}
print ($apply ? 'Changed' : 'Would change') . " $total button(s) in $blocks block(s) and $nodes node(s)\n";
