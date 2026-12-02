<?php

/**
 * @file
 * MMI content: repoint links that still use a D7 node number.
 *
 * D7 editors linked to pages as "node/141", "/node/168" or the full
 * "https://mmi.oregonstate.edu/node/141". The migration moves every MMI node
 * to nid + 400000, so those links now 404 or land on an unrelated agsci node
 * with the same number. Rewrite them to the migrated page's alias (or
 * /node/<new nid> when it has none), keeping any #fragment or ?query.
 *
 * Covers text fields and link fields on the inline blocks in MMI layouts and
 * on the MMI nodes themselves. A link whose target was not migrated is left
 * alone and reported.
 *
 * Usage: drush scr scripts-dev/mmi_fix_node_links.php [apply]
 */

$apply = in_array('apply', $extra ?? [], TRUE);
$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();
$text_types = ['text_long', 'text_with_summary', 'text'];
$offset = 400000;

$exists = array_flip($db->query("SELECT nid FROM {node} WHERE nid >= :a AND nid < :b", [':a' => $offset, ':b' => $offset + 100000])->fetchCol());
$aliases = [];
foreach ($db->query("SELECT path, alias FROM {path_alias} WHERE path LIKE '/node/4_____' AND status = 1 ORDER BY id") as $row) {
  $aliases[$row->path] = $row->alias;
}
$target = function (string $d7_nid) use ($exists, $aliases, $offset): ?string {
  $nid = $offset + (int) $d7_nid;
  if (!isset($exists[$nid])) {
    return NULL;
  }
  return $aliases['/node/' . $nid] ?? '/node/' . $nid;
};

$missing = [];
$fix = function ($entity, string $where) use ($text_types, $target, &$missing): int {
  $fixed = 0;
  foreach ($entity->getFieldDefinitions() as $name => $definition) {
    $type = $definition->getType();
    if (in_array($type, $text_types, TRUE)) {
      foreach ($entity->get($name) as $item) {
        $old = (string) $item->value;
        if (stripos($old, 'node/') === FALSE) {
          continue;
        }
        $new = preg_replace_callback('~(href\s*=\s*["\'])(?:https?://(?:www\.)?mmi\.oregonstate\.edu)?/?node/(\d+)((?:[#?][^"\']*)?)(["\'])~i', function ($m) use ($target, $where, &$missing, &$fixed) {
          // Already a migrated nid (this script's own alias-less output).
          if ((int) $m[2] >= 400000) {
            return $m[0];
          }
          $to = $target($m[2]);
          if ($to === NULL) {
            $missing[] = "$where: node/{$m[2]}";
            return $m[0];
          }
          $fixed++;
          return $m[1] . $to . $m[3] . $m[4];
        }, $old);
        if ($new !== $old) {
          $item->value = $new;
        }
      }
    }
    elseif ($type === 'link') {
      foreach ($entity->get($name) as $item) {
        if (preg_match('~^(?:internal:/|entity:|https?://(?:www\.)?mmi\.oregonstate\.edu/)node/(\d+)((?:[#?].*)?)$~i', (string) $item->uri, $m) && (int) $m[1] < 400000) {
          $to = $target($m[1]);
          if ($to === NULL) {
            $missing[] = "$where: $name node/{$m[1]}";
            continue;
          }
          $item->uri = 'internal:' . $to . $m[2];
          $fixed++;
        }
      }
    }
  }
  return $fixed;
};

$total = 0;
$touched = 0;
$seen = [];
$nids = array_keys($exists);
foreach (array_chunk($nids, 100) as $chunk) {
  foreach ($etm->getStorage('node')->loadMultiple($chunk) as $node) {
    if ($count = $fix($node, "node {$node->id()}")) {
      $total += $count;
      $touched++;
      print "node {$node->id()} ({$node->label()}): $count link(s)\n";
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
        if ($count = $fix($block, "node {$node->id()} block {$block->id()}")) {
          $total += $count;
          $touched++;
          print "node {$node->id()} ({$node->label()}) block {$block->id()}: $count link(s)\n";
          if ($apply) {
            $block->setNewRevision(FALSE);
            $block->save();
          }
        }
      }
    }
  }
}
foreach (array_unique($missing) as $line) {
  print "NOT MIGRATED, left alone: $line\n";
}
print ($apply ? 'Fixed' : 'Would fix') . " $total link(s) in $touched place(s); " . count(array_unique($missing)) . " link(s) to pages that were not migrated\n";
