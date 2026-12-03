<?php

/**
 * @file
 * Lists basic pages that are in no group, with a suggested group for each.
 *
 * Read-only. Writes scripts-dev/ungrouped_pages_suggested_groups.csv.
 * The suggestions are a hand-made reading of title, alias, domain and inbound
 * links as of 2026-12-02; pages not in the map come out as "review".
 *
 * Usage: drush scr scripts-dev/ungrouped_pages_report.php
 */

// nid => [action, group id, confidence, reason].
$suggest = [
  229801 => ['move', 11923, 'low', 'Student organisation page; no alias'],
  81211 => ['move', 16025, 'medium', 'EMT domain; old internship page, may be deletable'],
  81206 => ['move', 16025, 'medium', 'EMT domain; old internship page, may be deletable'],
  81201 => ['move', 16025, 'medium', 'EMT domain; old internship page, may be deletable'],
  66711 => ['move', 16025, 'high', 'EMT internship page, edited 2026-10'],
  67656 => ['move', 16025, 'high', 'EMT internship page, edited 2026-10'],
  66691 => ['move', 16025, 'high', 'EMT internship page, edited 2026-10'],
  67616 => ['move', 16025, 'high', 'EMT internship page'],
  67611 => ['move', 16025, 'high', 'EMT internship page, edited 2026-10'],
  67606 => ['move', 16025, 'medium', 'EMT internship landing page; title suggests a draft'],
  210786 => ['move', 67781, 'medium', 'Horticulture domain; same title as nid 210811, possible duplicate'],
  237136 => ['review', 8, 'low', 'Cannot tell which event this agenda belongs to'],
  222271 => ['move', 16067, 'high', 'Linked from Variety Trials in Wheat Research'],
  271881 => ['move', 140, 'medium', 'Communication programme page; AECS is the closest unit'],
  36046 => ['move', 167216, 'medium', 'ANRS archive page under /anrs-old; may be deletable'],
  107981 => ['move', 8, 'low', 'College-level page with no unit in title or alias'],
  5094 => ['delete', NULL, 'high', 'Alias already under /be-deleted'],
  5252 => ['delete', NULL, 'high', 'Alias already under /be-deleted'],
  5170 => ['delete', NULL, 'high', 'Alias already under /be-deleted'],
  5122 => ['delete', NULL, 'high', 'Alias already under /be-deleted'],
  5464 => ['delete', NULL, 'high', 'Alias already under /be-deleted'],
  5104 => ['delete', NULL, 'medium', 'Sibling of the /be-deleted 2013 news archive pages'],
  270476 => ['move', 16023, 'medium', 'Beaver Classic is a Food Science product'],
  270451 => ['move', 16023, 'medium', 'Beaver Classic is a Food Science product'],
  276076 => ['move', 11923, 'medium', 'Club awards belong with Student Clubs & Organizations'],
  67746 => ['move', 226236, 'low', 'Internal committee page; My CAS is the closest fit'],
  56714 => ['delete', NULL, 'medium', '2017 stub; the department group has its own home page'],
  77816 => ['move', 67781, 'high', 'Alias under /department-of-horticulture; horticulture domain'],
  215786 => ['move', 109891, 'medium', 'News announcement'],
  109571 => ['move', 226236, 'low', 'Internal how-to; My CAS is the closest fit'],
  55601 => ['review', 43, 'low', 'Title suggests an abandoned draft of the Farm Unit home page'],
  84201 => ['move', 11895, 'medium', 'Feature about the wildlife collection'],
  28596 => ['move', 26735, 'medium', 'Feature about COMES'],
  87086 => ['move', 8, 'low', 'College feature with no unit in title or alias'],
  27469 => ['move', 8, 'low', 'College feature with no unit in title or alias'],
  83626 => ['move', 25338, 'medium', 'Linked from The Source Spring 2018; near-duplicate of 83616 and 83426'],
  83616 => ['review', 25338, 'low', 'Near-duplicate of 83626; keep one'],
  83426 => ['review', 25338, 'low', 'Near-duplicate of 83626; keep one'],
  26513 => ['move', 16067, 'medium', 'Feature about wheat research'],
  107976 => ['move', 8, 'low', 'College-level page with no unit in title or alias'],
  238426 => ['move', 8, 'medium', 'Linked from Main and The Source pages'],
  63666 => ['review', 16025, 'low', 'Unpublished; EMT domain'],
  212101 => ['move', 16025, 'high', 'Linked from EMT blocks'],
  65591 => ['move', 16025, 'high', 'EMT graduate programme page'],
  65606 => ['move', 16025, 'high', 'Linked from the EMT graduate programmes page'],
  240366 => ['review', 184, 'low', 'Plant health page; unit is a guess'],
  210776 => ['move', 67781, 'high', 'Linked from Horticulture blocks'],
  210811 => ['move', 67781, 'high', 'Linked from Horticulture blocks'],
  224311 => ['move', 67781, 'high', 'Linked from Horticulture blocks'],
  242466 => ['move', 67781, 'high', 'Alias under /horticulture/department-horticulture'],
  210176 => ['move', 258266, 'medium', 'Graduate certificate; could equally sit in Department of Horticulture'],
  124871 => ['move', 16025, 'medium', 'EMT domain'],
  226541 => ['move', 213, 'high', 'Linked from Leadership Academy Feature Articles'],
  226536 => ['move', 213, 'high', 'Linked from Leadership Academy Feature Articles'],
  215491 => ['move', 213, 'medium', 'Edited with the LA newsletters; presumed their archive page'],
  89741 => ['move', 8, 'medium', 'Alias under /main'],
  57081 => ['move', 8, 'medium', 'Alias under /main'],
  109886 => ['move', 109891, 'medium', 'Media coverage belongs with News and Accolades'],
  64156 => ['move', 46636, 'medium', 'Pesticide handler training; EMT domain'],
  228336 => ['review', 109816, 'low', 'Unpublished NWREC page'],
  92726 => ['move', 11955, 'medium', 'Grant information belongs with Research'],
  270526 => ['move', 167216, 'medium', 'Sheep Center news; ANRS'],
  230881 => ['move', 67691, 'high', 'Alias under /perm; Permaculture group exists'],
  46617 => ['move', 42716, 'medium', 'Pollinator resource library'],
  48706 => ['move', 8, 'low', 'College-level page with no unit in title or alias'],
  284121 => ['move', 46636, 'high', 'Alias under /psep; linked from a PSEP block'],
  284116 => ['move', 46636, 'high', 'Alias under /psep; linked from a PSEP block'],
  42251 => ['move', 86926, 'medium', 'EMT Research Day; EMT Research Symposium group exists'],
  38781 => ['move', 86926, 'medium', 'EMT Research Day; EMT Research Symposium group exists'],
  60921 => ['move', 86926, 'medium', 'EMT Research Day; EMT Research Symposium group exists'],
  62516 => ['review', 86926, 'low', 'Title "Research Day 20182" suggests a duplicate of 60921'],
  63016 => ['move', 16025, 'medium', 'EMT seminar series'],
  56720 => ['review', 180, 'low', '2017 stub created with the Crop and Soil sub-groups'],
  56730 => ['review', 180, 'low', '2017 stub created with the Crop and Soil sub-groups'],
  56732 => ['review', 180, 'low', '2017 stub; linked from a crop production page'],
  238891 => ['move', 233091, 'low', 'Ornamental crop diseases; nursery IPM is a guess'],
  239666 => ['move', 8, 'low', 'College event page with no unit in title or alias'],
  239216 => ['move', 8, 'low', 'College recruitment page with no unit in title or alias'],
];

$db = \Drupal::database();
$pages = $db->query("SELECT nid, title, status, created, changed FROM {node_field_data} WHERE type = 'page' AND nid < 400000 AND nid NOT IN (SELECT entity_id FROM {group_relationship_field_data} WHERE plugin_id LIKE 'group_node:%') ORDER BY nid")->fetchAllAssoc('nid');
$labels = $db->query("SELECT id, label FROM {groups_field_data}")->fetchAllKeyed();

// Inbound links: other bodies mentioning the node path, uuid or an alias.
$needles = [];
$alias = [];
foreach ($pages as $nid => $p) {
  $uuid = $db->query("SELECT uuid FROM {node} WHERE nid = :n", [':n' => $nid])->fetchField();
  $needles[$nid] = ["/node/$nid\"", "/node/$nid<", $uuid];
  $aliases = $db->query("SELECT alias FROM {path_alias} WHERE path = :p AND status = 1 ORDER BY id", [':p' => "/node/$nid"])->fetchCol();
  $alias[$nid] = end($aliases) ?: '';
  foreach ($aliases as $a) {
    array_push($needles[$nid], $a . '"', $a . '#', $a . '?');
  }
}
$hits = [];
foreach (['node' => 'node__body', 'block' => 'block_content__body'] as $kind => $table) {
  foreach ($db->query("SELECT entity_id id, body_value v FROM {" . $table . "}") as $row) {
    foreach ($needles as $nid => $list) {
      if ($kind === 'node' && $row->id == $nid) {
        continue;
      }
      foreach ($list as $needle) {
        if (strpos($row->v, $needle) !== FALSE) {
          $hits[$nid]["$kind:$row->id"] = TRUE;
          break;
        }
      }
    }
  }
}

$file = DRUPAL_ROOT . '/../scripts-dev/ungrouped_pages_suggested_groups.csv';
$out = fopen($file, 'w');
fputcsv($out, ['nid', 'title', 'published', 'created', 'changed', 'alias', 'domains', 'inbound_links', 'redirects_to_it', 'suggested_action', 'suggested_group_id', 'suggested_group', 'confidence', 'reason', 'decision']);
$tally = [];
foreach ($pages as $nid => $p) {
  [$action, $gid, $confidence, $reason] = $suggest[$nid] ?? ['review', NULL, 'low', 'Not in the suggestion map'];
  $domains = $db->query("SELECT field_domain_access_target_id FROM {node__field_domain_access} WHERE entity_id = :n", [':n' => $nid])->fetchCol();
  $redirects = $db->query("SELECT COUNT(*) FROM {redirect} WHERE redirect_redirect__uri IN (:a, :b)", [':a' => "internal:/node/$nid", ':b' => "entity:node/$nid"])->fetchField();
  if ($gid && !isset($labels[$gid])) {
    throw new \RuntimeException("Group $gid for node $nid does not exist");
  }
  fputcsv($out, [
    $nid, $p->title, $p->status ? 'yes' : 'no', date('Y-m-d', $p->created), date('Y-m-d', $p->changed),
    $alias[$nid], implode(' ', $domains), count($hits[$nid] ?? []), $redirects,
    $action, $gid, $gid ? $labels[$gid] : '', $confidence, $reason, '',
  ]);
  $tally[$action][$confidence] = ($tally[$action][$confidence] ?? 0) + 1;
}
fclose($out);
print count($pages) . " pages written to $file\n";
print "unmapped: " . count(array_diff_key($pages, $suggest)) . "; map entries no longer ungrouped: " . count(array_diff_key($suggest, $pages)) . "\n";
print json_encode($tally) . "\n";
