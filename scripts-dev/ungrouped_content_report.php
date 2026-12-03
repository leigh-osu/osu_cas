<?php

/**
 * @file
 * Lists every node that is in no group, except publications and profiles.
 *
 * Read-only. Writes scripts-dev/ungrouped_content.csv.
 *
 * Usage: drush scr scripts-dev/ungrouped_content_report.php
 */

$db = \Drupal::database();
$nodes = $db->query("SELECT nid, type, title, status, created, changed FROM {node_field_data} WHERE type NOT IN ('publications', 'osu_profile') AND nid NOT IN (SELECT entity_id FROM {group_relationship_field_data} WHERE plugin_id LIKE 'group_node:%') ORDER BY (nid >= 400000), type, nid")->fetchAll();

$file = DRUPAL_ROOT . '/../scripts-dev/ungrouped_content.csv';
$out = fopen($file, 'w');
fputcsv($out, ['nid', 'type', 'title', 'published', 'created', 'changed', 'alias', 'domains', 'source']);
$tally = [];
foreach ($nodes as $n) {
  $alias = $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id DESC", [':p' => "/node/$n->nid"])->fetchField() ?: '';
  $domains = $db->query("SELECT field_domain_access_target_id FROM {node__field_domain_access} WHERE entity_id = :n", [':n' => $n->nid])->fetchCol();
  $source = $n->nid >= 400000 ? 'mmi migration (local)' : 'agsci';
  fputcsv($out, [$n->nid, $n->type, $n->title, $n->status ? 'yes' : 'no', date('Y-m-d', $n->created), date('Y-m-d', $n->changed), $alias, implode(' ', $domains), $source]);
  $tally[$source][$n->type] = ($tally[$source][$n->type] ?? 0) + 1;
}
fclose($out);
print count($nodes) . " nodes written to $file\n" . json_encode($tally) . "\n";
