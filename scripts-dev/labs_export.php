<?php

/**
 * @file
 * Labs move, step 2: export one bundle per lab from the D7 Labs database.
 *
 * Plain PHP, no Drupal bootstrap: it reads the D7 `labs` database over PDO and
 * the D7 files directory, and writes
 *
 *   scripts-dev/labs_bundle/<lab>/bundle.json
 *   scripts-dev/labs_bundle/<lab>/files/<path under the D7 public files dir>
 *
 * The bundle is everything the import needs, so it can be copied to an
 * environment that cannot reach the D7 database. It holds:
 *  - the lab's published nodes, every field resolved to plain values (file
 *    ids, term names, list labels, field-collection rows, map locations),
 *    plus the unpublished nodes named in $labs[..]['include_unpublished'],
 *  - Biblio records with type name, ordered contributors and keywords,
 *  - the files in use (field values, file_usage, media tokens in text) with
 *    alt, title and caption,
 *  - the lab menu tree, footer block, front page, aliases and the redirects
 *    that point at exported nodes,
 *  - a report: unpublished nodes that are a front page or menu target, links
 *    to nodes outside the bundle, files missing on disk.
 *
 * Nothing is written to D7. Rerunning replaces bundle.json, copies files
 * whose size differs and removes files the bundle no longer references.
 *
 * Usage (from the osu-cas web container, which reaches the D7 database as
 * ddev-agscid7-db and mounts the D7 docroot at /var/www/d7):
 *   ddev exec php scripts-dev/labs_export.php all
 *   ddev exec php scripts-dev/labs_export.php ecohydrology
 *   ddev exec php scripts-dev/labs_export.php bionaz --no-files
 *
 * Overrides: LABS_DB_DSN, LABS_DB_USER, LABS_DB_PASS, LABS_FILES_DIR.
 */

$labs = [
  'ecohydrology' => [
    'domain_id' => 5,
    'menu' => 'menu-ecohydrology',
    'footer_block' => 'Footer Ecohydrology',
    'include_unpublished' => [],
  ],
  'bionaz' => [
    'domain_id' => 6,
    'menu' => 'menu-bionaz-lab',
    'footer_block' => 'Footer Bionaz Lab',
    // People landing page, unpublished by mistake on 2026-12-03.
    'include_unpublished' => [150],
  ],
  'garcia' => [
    'domain_id' => 7,
    'menu' => 'menu-garcia-lab',
    'footer_block' => 'Footer Garcia',
    // People landing page, unpublished by mistake on 2026-12-03.
    'include_unpublished' => [186],
  ],
];

$args = array_slice($argv, 1);
$copy_files = !in_array('--no-files', $args, TRUE);
$which = current(array_filter($args, fn($a) => !str_starts_with($a, '--'))) ?: '';
if ($which !== 'all' && !isset($labs[$which])) {
  fwrite(STDERR, "Usage: php labs_export.php <all|" . implode('|', array_keys($labs)) . "> [--no-files]\n");
  exit(1);
}

$pdo = new PDO(
  getenv('LABS_DB_DSN') ?: 'mysql:host=ddev-agscid7-db;dbname=labs;charset=utf8mb4',
  getenv('LABS_DB_USER') ?: 'db',
  getenv('LABS_DB_PASS') ?: 'db',
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$files_dir = rtrim(getenv('LABS_FILES_DIR') ?: '/var/www/d7/sites/labs7/files', '/');
$out_root = __DIR__ . '/labs_bundle';

$rows = function (string $sql, array $params = []) use ($pdo): array {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  return $st->fetchAll();
};
$in = fn(array $ids) => implode(',', array_map('intval', $ids)) ?: '0';

// Field definitions: instances per entity type and bundle, and list labels.
$instances = [];
$field_info = [];
foreach ($rows("SELECT i.entity_type, i.bundle, i.field_name, c.type, c.cardinality, c.data
    FROM field_config_instance i JOIN field_config c ON c.id = i.field_id
    WHERE i.deleted = 0 AND c.deleted = 0") as $r) {
  $instances[$r['entity_type']][$r['bundle']][] = $r['field_name'];
  if (!isset($field_info[$r['field_name']])) {
    $data = @unserialize($r['data'], ['allowed_classes' => FALSE]);
    $field_info[$r['field_name']] = [
      'type' => $r['type'],
      'labels' => $data['settings']['allowed_values'] ?? [],
    ];
  }
}

$term_names = array_column($rows("SELECT t.tid, t.name, v.machine_name FROM taxonomy_term_data t
    JOIN taxonomy_vocabulary v ON v.vid = t.vid"), NULL, 'tid');
$biblio_types = array_column($rows("SELECT tid, name FROM biblio_types"), 'name', 'tid');
$contributor_types = array_column($rows("SELECT auth_type, title FROM biblio_contributor_type_data"), 'title', 'auth_type');
$node_domain = array_column($rows("SELECT n.nid, n.type, n.status, n.title, da.gid FROM node n
    LEFT JOIN domain_access da ON da.nid = n.nid AND da.realm = 'domain_id'"), NULL, 'nid');

/**
 * Field values of one entity, column prefixes removed, typed extras added.
 */
$read_fields = function (string $entity_type, string $bundle, int $id, array &$fids) use (&$read_fields, $instances, $field_info, $rows, $term_names, $node_domain): array {
  $out = [];
  foreach ($instances[$entity_type][$bundle] ?? [] as $field) {
    $type = $field_info[$field]['type'];
    $items = [];
    foreach ($rows("SELECT * FROM `field_data_$field` WHERE entity_type = ? AND entity_id = ? AND deleted = 0 ORDER BY delta", [$entity_type, $id]) as $row) {
      $item = [];
      foreach ($row as $column => $value) {
        if (str_starts_with($column, $field . '_')) {
          $item[substr($column, strlen($field) + 1)] = $value;
        }
      }
      switch ($type) {
        case 'file':
        case 'image':
          $fids[(int) $item['fid']] = TRUE;
          break;

        case 'list_text':
        case 'list_boolean':
        case 'list_integer':
          $item['label'] = $field_info[$field]['labels'][$item['value']] ?? NULL;
          break;

        case 'entityreference':
          $target = (int) $item['target_id'];
          if (str_contains($field, 'tags')) {
            $item['term'] = $term_names[$target]['name'] ?? NULL;
          }
          elseif (isset($node_domain[$target])) {
            $item['node'] = [
              'type' => $node_domain[$target]['type'],
              'title' => $node_domain[$target]['title'],
              'status' => (int) $node_domain[$target]['status'],
              'domain_id' => (int) $node_domain[$target]['gid'],
            ];
          }
          break;

        case 'field_collection':
          $item['fields'] = $read_fields('field_collection_item', $field, (int) $item['value'], $fids);
          break;

        case 'getlocations_fields':
          $location = $rows("SELECT glid, name, street, additional, city, province, postal_code, country, address, latitude, longitude
              FROM getlocations_fields WHERE glid = ?", [$item['glid']]);
          $item['location'] = $location[0] ?? NULL;
          break;

        case 'link_field':
          unset($item['attributes']);
          break;
      }
      foreach (['value', 'summary'] as $text_column) {
        if (isset($item[$text_column]) && is_string($item[$text_column]) && preg_match_all('/\[\[\{.*?"fid":"?(\d+)"?.*?\}\]\]/s', $item[$text_column], $m)) {
          foreach ($m[1] as $fid) {
            $fids[(int) $fid] = TRUE;
          }
          $item['media_token_fids'] = array_map('intval', $m[1]);
        }
        // Files linked by address rather than through a file field.
        if (isset($item[$text_column]) && is_string($item[$text_column]) && preg_match_all('#(?:href|src)="(?:https?://[^/"]+)?/sites/labs7/files/([^"?\#]+)#i', $item[$text_column], $m)) {
          foreach ($m[1] as $linked) {
            $GLOBALS['labs_linked_files'][urldecode($linked)] = TRUE;
          }
        }
      }
      $items[] = $item;
    }
    if ($items) {
      $out[$field] = $items;
    }
  }
  return $out;
};

foreach ($labs as $key => $lab) {
  if ($which !== 'all' && $which !== $key) {
    continue;
  }
  $domain = $rows("SELECT domain_id, subdomain, sitename, valid FROM domain WHERE domain_id = ?", [$lab['domain_id']])[0];
  $conf = $rows("SELECT settings FROM domain_conf WHERE domain_id = ?", [$lab['domain_id']]);
  $conf = $conf ? (@unserialize($conf[0]['settings'], ['allowed_classes' => FALSE]) ?: []) : [];
  $front_nid = preg_match('#^node/(\d+)$#', $conf['site_frontpage'] ?? '', $m) ? (int) $m[1] : NULL;

  $node_rows = $rows("SELECT n.nid, n.vid, n.type, n.title, n.status, n.created, n.changed, n.sticky, u.name AS author
      FROM node n JOIN domain_access da ON da.nid = n.nid AND da.realm = 'domain_id'
      LEFT JOIN users u ON u.uid = n.uid
      WHERE da.gid = ? AND (n.status = 1 OR n.nid IN (" . $in($lab['include_unpublished']) . "))
      ORDER BY n.nid", [$lab['domain_id']]);
  $nids = array_column($node_rows, 'nid');
  $nid_set = array_fill_keys($nids, TRUE);

  $aliases = [];
  foreach ($rows("SELECT pid, source, alias FROM url_alias WHERE source IN ('" . implode("','", array_map(fn($n) => "node/$n", $nids)) . "') ORDER BY pid") as $r) {
    $aliases[(int) substr($r['source'], 5)][] = $r['alias'];
  }

  $fids = [];
  $GLOBALS['labs_linked_files'] = [];
  $nodes = [];
  $counts = [];
  foreach ($node_rows as $n) {
    $nid = (int) $n['nid'];
    $node = [
      'nid' => $nid,
      'vid' => (int) $n['vid'],
      'type' => $n['type'],
      'title' => $n['title'],
      'status' => (int) $n['status'],
      'created' => (int) $n['created'],
      'changed' => (int) $n['changed'],
      'author' => $n['author'],
      // The last alias is the one D7 serves; earlier ones still resolve.
      'alias' => $aliases[$nid] ? end($aliases[$nid]) : NULL,
      'other_aliases' => array_slice($aliases[$nid] ?? [], 0, -1),
      'is_front' => $nid === $front_nid,
      'fields' => $read_fields('node', $n['type'], $nid, $fids),
    ];
    if ($n['type'] === 'biblio') {
      $b = $rows("SELECT * FROM biblio WHERE vid = ?", [$n['vid']])[0] ?? [];
      $biblio = [];
      foreach ($b as $column => $value) {
        if ($value !== NULL && $value !== '' && !in_array($column, ['nid', 'vid', 'biblio_md5', 'biblio_coins', 'biblio_formats'], TRUE)) {
          $biblio[substr($column, 7)] = $value;
        }
      }
      $biblio['type_name'] = $biblio_types[$b['biblio_type'] ?? 0] ?? NULL;
      $biblio['contributors'] = array_map(fn($c) => [
        'rank' => (int) $c['rank'],
        'category' => (int) $c['auth_category'],
        'role' => $contributor_types[$c['auth_type']] ?? NULL,
        'name' => $c['name'],
        'lastname' => $c['lastname'],
        'firstname' => $c['firstname'],
        'initials' => $c['initials'],
        'suffix' => $c['suffix'],
      ], $rows("SELECT c.rank, c.auth_category, c.auth_type, d.name, d.lastname, d.firstname, d.initials, d.suffix
          FROM biblio_contributor c JOIN biblio_contributor_data d ON d.cid = c.cid
          WHERE c.vid = ? ORDER BY c.auth_category, c.rank", [$n['vid']]));
      $biblio['keywords'] = array_column($rows("SELECT d.word FROM biblio_keyword k JOIN biblio_keyword_data d ON d.kid = k.kid
          WHERE k.vid = ? ORDER BY d.word", [$n['vid']]), 'word');
      $node['biblio'] = $biblio;
    }
    $nodes[] = $node;
    $counts[$n['type']] = ($counts[$n['type']] ?? 0) + 1;
  }

  // Files: field values and tokens collected above, plus file_usage.
  foreach ($rows("SELECT DISTINCT fid FROM file_usage WHERE type = 'node' AND id IN (" . $in($nids) . ")") as $r) {
    $fids[(int) $r['fid']] = TRUE;
  }
  $files = [];
  $missing_files = [];
  $bytes = 0;
  $keep = [];
  foreach ($rows("SELECT fid, filename, uri, filemime, filesize, type, timestamp FROM file_managed WHERE fid IN (" . $in(array_keys($fids)) . ") ORDER BY fid") as $f) {
    $fid = (int) $f['fid'];
    $extra = [];
    foreach (['alt' => 'field_file_image_alt_text', 'title' => 'field_file_image_title_text', 'caption' => 'field_file_image_caption'] as $name => $field) {
      $value = $rows("SELECT `{$field}_value` v FROM `field_data_$field` WHERE entity_type = 'file' AND entity_id = ? AND deleted = 0", [$fid]);
      $extra[$name] = $value[0]['v'] ?? NULL;
    }
    $relative = preg_replace('#^public://#', '', $f['uri']);
    $is_public = $relative !== $f['uri'];
    $source = "$files_dir/$relative";
    $on_disk = $is_public && is_file($source);
    $files[$fid] = [
      'fid' => $fid,
      'filename' => $f['filename'],
      'uri' => $f['uri'],
      'path' => $is_public ? $relative : NULL,
      'mime' => $f['filemime'],
      'size' => (int) $f['filesize'],
      'type' => $f['type'],
      'timestamp' => (int) $f['timestamp'],
      'on_disk' => $on_disk,
    ] + $extra;
    if (!$on_disk) {
      $missing_files[] = ['fid' => $fid, 'uri' => $f['uri']];
      continue;
    }
    $bytes += filesize($source);
    $keep[$relative] = TRUE;
    if ($copy_files) {
      $target = "$out_root/$key/files/$relative";
      if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0775, TRUE);
      }
      if (!is_file($target) || filesize($target) !== filesize($source)) {
        copy($source, $target);
      }
    }
  }
  foreach (array_keys($fids) as $fid) {
    if (!isset($files[$fid])) {
      $missing_files[] = ['fid' => $fid, 'uri' => NULL, 'note' => 'no file_managed row'];
    }
  }
  // Files that text links to by address and no file field carries.
  $linked_files = [];
  foreach (array_keys($GLOBALS['labs_linked_files']) as $relative) {
    if (isset($keep[$relative])) {
      continue;
    }
    if (!is_file("$files_dir/$relative")) {
      $missing_files[] = ['fid' => NULL, 'uri' => "public://$relative", 'note' => 'linked from text'];
      continue;
    }
    $linked_files[] = $relative;
    $keep[$relative] = TRUE;
    $bytes += filesize("$files_dir/$relative");
    if ($copy_files) {
      $target = "$out_root/$key/files/$relative";
      if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0775, TRUE);
      }
      if (!is_file($target) || filesize($target) !== filesize("$files_dir/$relative")) {
        copy("$files_dir/$relative", $target);
      }
    }
  }
  // Drop bundle files that are no longer referenced.
  $removed = 0;
  if ($copy_files && is_dir("$out_root/$key/files")) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$out_root/$key/files", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
      $relative = substr($file->getPathname(), strlen("$out_root/$key/files/"));
      if (!isset($keep[$relative])) {
        unlink($file->getPathname());
        $removed++;
      }
    }
  }

  // Menu tree.
  $menu = [];
  $report = ['unpublished_front_or_menu_targets' => [], 'menu_links_outside_bundle' => [], 'member_links_outside_bundle' => []];
  foreach ($rows("SELECT mlid, plid, link_path, link_title, hidden, external, expanded, weight, depth FROM menu_links
      WHERE menu_name = ? ORDER BY depth, weight, link_title", [$lab['menu']]) as $link) {
    $target_nid = preg_match('#^node/(\d+)$#', $link['link_path'], $m) ? (int) $m[1] : NULL;
    $entry = [
      'mlid' => (int) $link['mlid'],
      'plid' => (int) $link['plid'],
      'title' => $link['link_title'],
      'path' => $link['link_path'],
      'nid' => $target_nid,
      'in_bundle' => $target_nid ? isset($nid_set[$target_nid]) : NULL,
      'hidden' => (int) $link['hidden'],
      'external' => (int) $link['external'],
      'expanded' => (int) $link['expanded'],
      'weight' => (int) $link['weight'],
      'depth' => (int) $link['depth'],
    ];
    $menu[] = $entry;
    if ($target_nid && !$link['hidden']) {
      $target = $node_domain[$target_nid] ?? NULL;
      if (!$target || !$target['status']) {
        $report['unpublished_front_or_menu_targets'][] = ['nid' => $target_nid, 'why' => 'menu: ' . $link['link_title'], 'title' => $target['title'] ?? NULL, 'in_bundle' => isset($nid_set[$target_nid])];
      }
      if (!isset($nid_set[$target_nid])) {
        $report['menu_links_outside_bundle'][] = ['title' => $link['link_title'], 'path' => $link['link_path']];
      }
    }
  }
  if ($front_nid && empty($node_domain[$front_nid]['status'])) {
    $report['unpublished_front_or_menu_targets'][] = ['nid' => $front_nid, 'why' => 'front page', 'title' => $node_domain[$front_nid]['title'] ?? NULL, 'in_bundle' => isset($nid_set[$front_nid])];
  }
  foreach ($nodes as $node) {
    foreach ($node['fields']['field_project_members'] ?? [] as $member) {
      $target = $member['fields']['field_fc_projectmem_onsite'][0]['target_id'] ?? NULL;
      if ($target && !isset($nid_set[(int) $target])) {
        $report['member_links_outside_bundle'][] = ['project' => $node['nid'], 'person_nid' => (int) $target, 'title' => $node_domain[$target]['title'] ?? NULL, 'status' => isset($node_domain[$target]) ? (int) $node_domain[$target]['status'] : NULL];
      }
    }
  }
  $report['files_missing_on_disk'] = $missing_files;

  $footer = $rows("SELECT bid, info, body, format FROM block_custom WHERE info = ?", [$lab['footer_block']])[0] ?? NULL;
  $redirects = [];
  foreach ($rows("SELECT rid, source, redirect, status_code, count, status FROM redirect WHERE redirect IN ('" . implode("','", array_map(fn($n) => "node/$n", $nids)) . "') ORDER BY rid") as $r) {
    $redirects[] = [
      'rid' => (int) $r['rid'],
      'source' => $r['source'],
      'nid' => (int) substr($r['redirect'], 5),
      'status_code' => (int) $r['status_code'],
      'hits' => (int) $r['count'],
      'enabled' => (int) $r['status'],
    ];
  }
  $unpublished_left = (int) $rows("SELECT COUNT(*) c FROM node n JOIN domain_access da ON da.nid = n.nid AND da.realm = 'domain_id'
      WHERE da.gid = ? AND n.status = 0 AND n.nid NOT IN (" . $in($lab['include_unpublished']) . ")", [$lab['domain_id']])[0]['c'];

  $bundle = [
    'meta' => [
      'lab' => $key,
      'd7_domain_id' => (int) $domain['domain_id'],
      'hostname' => $domain['subdomain'],
      'sitename' => $domain['sitename'],
      'slogan' => $conf['site_slogan'] ?? '',
      'front_nid' => $front_nid,
      'menu_name' => $lab['menu'],
      'exported' => gmdate('c'),
      'source_newest_changed' => max(array_column($node_rows, 'changed')),
      'include_unpublished' => $lab['include_unpublished'],
      'counts' => $counts + ['_nodes' => count($nodes), '_files' => count($files), '_file_bytes' => $bytes, '_redirects' => count($redirects), '_menu_links' => count($menu), '_unpublished_left_behind' => $unpublished_left],
    ],
    'list_labels' => array_filter(array_map(fn($f) => $f['labels'], array_intersect_key($field_info, array_flip(['field_person_type', 'field_person_status', 'field_fc_projectmem_role'])))),
    'nodes' => $nodes,
    'files' => array_values($files),
    'linked_files' => $linked_files,
    'menu' => $menu,
    'footer' => $footer,
    'redirects' => $redirects,
    'report' => $report,
  ];
  if (!is_dir("$out_root/$key")) {
    mkdir("$out_root/$key", 0775, TRUE);
  }
  $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  file_put_contents("$out_root/$key/bundle.json", $json . "\n");

  ksort($counts);
  echo "\n=== $key ({$domain['subdomain']})\n";
  echo '  nodes: ' . count($nodes) . ' (' . implode(', ', array_map(fn($t, $c) => "$t $c", array_keys($counts), $counts)) . ")\n";
  echo '  unpublished included: ' . (implode(', ', $lab['include_unpublished']) ?: 'none') . "; left behind: $unpublished_left\n";
  echo '  files: ' . count($files) . ($linked_files ? ' + ' . count($linked_files) . ' linked by address' : '') . ', ' . round($bytes / 1048576) . ' MB on disk' . ($copy_files ? '' : ' (not copied)') . ($removed ? ", $removed stale removed" : '') . "\n";
  echo '  menu links: ' . count($menu) . '; redirects: ' . count($redirects) . '; newest change: ' . date('Y-m-d H:i', $bundle['meta']['source_newest_changed']) . "\n";
  foreach ($report as $name => $list) {
    echo "  $name: " . count($list) . "\n";
    foreach (array_slice($list, 0, 12) as $entry) {
      echo '    - ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
  }
  echo '  bundle.json: ' . round(strlen($json) / 1024) . " KB\n";
}
