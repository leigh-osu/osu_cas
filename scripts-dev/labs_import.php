<?php

/**
 * @file
 * Labs move, step 3: import a lab bundle made by labs_export.php.
 *
 * Reads scripts-dev/labs_bundle/<lab>/bundle.json (or LABS_BUNDLE_DIR/<lab>)
 * and creates or updates entities through the entity API. The lab's group
 * must exist (labs_import_groups.php). Every entity is recorded in
 * labs_import_map (lab, D7 type, D7 id, entity type, entity id, D7 changed,
 * created_here), which makes a rerun safe, limits a later run to what changed
 * on D7, and lists what a rollback may delete. A reused entity (an existing
 * publication or profile) has created_here = 0 and is never overwritten: it
 * only gains the group relationship and the lab domain.
 *
 * Steps, in order (all of them unless --step names some):
 *   files         files into public://labs/<lab>/, media for all but portraits
 *   profiles      person -> osu_profile + group relationship with a
 *                 membership type; existing profiles matched by email are
 *                 reused; name-only matches wait for a yes in $name_matches
 *   publications  biblio -> publications; existing ones matched by DOI, then
 *                 exact title, are reused
 *   projects      project -> project
 *   stories       news -> story
 *   pages         page, home_page and the three listing pages -> page, plus
 *                 a generated Lab alumni page
 *   text          media tokens -> <drupal-media>, links to the lab's old
 *                 hostname -> D10 paths
 *   menu          the group menu, then the group home page, its alias and
 *                 the domain front page
 *   redirects     old aliases and D7 redirects -> redirect entities; a source
 *                 that already resolves on D10 is skipped and reported
 *   urls          writes <bundle>/urls.txt: every imported path, for the
 *                 anonymous render check
 *
 * Dry run by default (reads only; counts what it would do).
 *
 * Usage:
 *   drush scr scripts-dev/labs_import.php -- --lab=bionaz
 *   drush scr scripts-dev/labs_import.php -- --lab=bionaz --apply
 *   drush scr scripts-dev/labs_import.php -- --lab=bionaz --apply --step=text,menu
 *   drush scr scripts-dev/labs_import.php -- --lab=bionaz --apply --force
 */

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\pathauto\PathautoState;
use Drupal\redirect\Entity\Redirect;
use Drupal\taxonomy\Entity\Term;

$apply = in_array('--apply', $extra ?? [], TRUE);
// Rebuild every node the import created, changed on D7 or not.
$force_all = in_array('--force', $extra ?? [], TRUE);
$lab = NULL;
$steps = NULL;
foreach ($extra ?? [] as $arg) {
  if (str_starts_with($arg, '--lab=')) {
    $lab = substr($arg, 6);
  }
  if (str_starts_with($arg, '--step=')) {
    $steps = explode(',', substr($arg, 7));
  }
}

$labs = [
  'ecohydrology' => ['domain' => 'ecohydrology_oregonstate_edu', 'd7_domain' => 5, 'pi_mail' => 'carlos.ochoa@oregonstate.edu'],
  'bionaz' => ['domain' => 'bionaz_anrs_oregonstate_edu', 'd7_domain' => 6, 'pi_mail' => 'massimo.bionaz@oregonstate.edu'],
  'garcia' => ['domain' => 'garcia_fw_oregonstate_edu', 'd7_domain' => 7, 'pi_mail' => 'tiffany.garcia@oregonstate.edu'],
];

// People whose only match to an existing profile is their name. Each needs a
// decision: the nid of the existing profile to reuse, or 'new' to create a
// separate profile. Until a D7 person nid is listed here that person is not
// imported and is reported as pending.
$name_matches = [
  // D7 person nid => D10 profile nid | 'new'.
  // All ten confirmed as the same person on 2026-12-29.
  // Ecohydrology.
  626 => 300846,
  1806 => 302035,
  1366 => 301585,
  1686 => 301449,
  // Bionaz.
  481 => 301188,
  746 => 301563,
  // Garcia.
  202 => 300619,
  224 => 300621,
  931 => 301283,
  941 => 300943,
];

// D7 person type and status -> membership type term name.
$membership_current = [
  'API' => 'Principal Investigator',
  'GRA' => 'Graduate Research Assistant',
  'FRA' => 'Faculty Research Assistant',
  'postdoc' => 'Postdoc',
  'student' => 'Undergraduate Student',
  'tech' => 'Research Support',
  'vg' => 'Graduate Student',
  'vs' => 'Visiting Scientist',
  '' => 'Associated Faculty',
];
$membership_alumni = [
  'GRA' => 'Former Student',
  'student' => 'Former Student',
  'vg' => 'Former Student',
  'vs' => 'Former Visiting Scientist',
  'postdoc' => 'Former Staff and Post-Docs',
  'FRA' => 'Former Staff and Post-Docs',
  'tech' => 'Former Staff and Post-Docs',
  'API' => 'Alumni',
  '' => 'Alumni',
];

if (!isset($labs[$lab])) {
  echo "Usage: drush scr scripts-dev/labs_import.php -- --lab=<" . implode('|', array_keys($labs)) . "> [--apply] [--step=a,b]\n";
  return;
}
$all_steps = ['files', 'profiles', 'publications', 'projects', 'stories', 'pages', 'text', 'menu', 'redirects', 'urls'];
$steps = $steps ?: $all_steps;
if ($bad = array_diff($steps, $all_steps)) {
  echo 'Unknown step: ' . implode(', ', $bad) . "\n";
  return;
}

$bundle_dir = rtrim(getenv('LABS_BUNDLE_DIR') ?: __DIR__ . '/labs_bundle', '/') . "/$lab";
if (!is_file("$bundle_dir/bundle.json")) {
  echo "No bundle at $bundle_dir/bundle.json\n";
  return;
}
$bundle = json_decode(file_get_contents("$bundle_dir/bundle.json"), TRUE, 512, JSON_THROW_ON_ERROR);
$cfg = $labs[$lab];
$etm = \Drupal::entityTypeManager();
$db = \Drupal::database();
$node_storage = $etm->getStorage('node');

$stats = [];
$notes = [];
$count = function (string $what) use (&$stats) {
  $stats[$what] = ($stats[$what] ?? 0) + 1;
};
$note = function (string $line) use (&$notes) {
  $notes[] = $line;
};
echo ($apply ? '== APPLY' : '== DRY RUN (nothing is written)') . " · $lab · bundle exported {$bundle['meta']['exported']} ==\n";

if (!$db->schema()->tableExists('labs_import_map')) {
  echo "labs_import_map does not exist: run labs_import_groups.php first.\n";
  return;
}

// ---------------------------------------------------------------- map ----
$map_cache = [];
foreach ($db->select('labs_import_map', 'm')->fields('m')->condition('lab', $lab)->execute() as $row) {
  $map_cache[$row->d7_type][$row->d7_id][$row->entity_type] = $row;
}
$map_get = function (string $d7_type, $d7_id, string $entity_type) use (&$map_cache) {
  return $map_cache[$d7_type][(string) $d7_id][$entity_type] ?? NULL;
};
$map_id = function (string $d7_type, $d7_id, string $entity_type) use ($map_get) {
  $row = $map_get($d7_type, $d7_id, $entity_type);
  return $row ? (int) $row->entity_id : NULL;
};
$map_set = function (string $d7_type, $d7_id, string $entity_type, int $entity_id, int $changed = 0, int $created_here = 1) use ($db, $lab, &$map_cache) {
  $db->merge('labs_import_map')
    ->keys(['lab' => $lab, 'd7_type' => $d7_type, 'd7_id' => (string) $d7_id, 'entity_type' => $entity_type])
    ->fields(['entity_id' => $entity_id, 'd7_changed' => $changed, 'created_here' => $created_here])
    ->execute();
  $map_cache[$d7_type][(string) $d7_id][$entity_type] = (object) ['entity_id' => $entity_id, 'd7_changed' => $changed, 'created_here' => $created_here];
};
$map_delete = function (string $d7_type, $d7_id, string $entity_type) use ($db, $lab, &$map_cache) {
  $db->delete('labs_import_map')->condition('lab', $lab)->condition('d7_type', $d7_type)
    ->condition('d7_id', (string) $d7_id)->condition('entity_type', $entity_type)->execute();
  unset($map_cache[$d7_type][(string) $d7_id][$entity_type]);
};

$group_id = $map_id('domain', $cfg['d7_domain'], 'group');
$group = $group_id ? $etm->getStorage('group')->load($group_id) : NULL;
if (!$group) {
  echo "The $lab group is not in labs_import_map: run labs_import_groups.php first.\n";
  return;
}
$group_path = $group->get('field_group_path')->value;
$domain_id = $cfg['domain'];
echo "group {$group->id()} \"{$group->label()}\" at /$group_path, domain $domain_id\n";

// ------------------------------------------------------------ helpers ----
$d7 = [];
foreach ($bundle['nodes'] as $n) {
  $d7[$n['nid']] = $n;
}
$files = array_column($bundle['files'], NULL, 'fid');
$fv = function (array $node, string $field, string $column = 'value', int $delta = 0) {
  return $node['fields'][$field][$delta][$column] ?? NULL;
};

$term_cache = [];
$term = function (string $vid, string $name, bool $create = TRUE) use ($etm, $apply, &$term_cache, $count) {
  $name = trim(preg_replace('/\s+/', ' ', $name));
  if ($name === '') {
    return NULL;
  }
  $name = Unicode::truncate($name, 255);
  $key = $vid . ':' . mb_strtolower($name);
  if (!array_key_exists($key, $term_cache)) {
    $found = $etm->getStorage('taxonomy_term')->loadByProperties(['vid' => $vid, 'name' => $name]);
    $term_cache[$key] = $found ? (int) min(array_keys($found)) : NULL;
  }
  if (!$term_cache[$key] && $create) {
    $count("term created: $vid");
    if ($apply) {
      $t = Term::create(['vid' => $vid, 'name' => $name]);
      $t->save();
      $term_cache[$key] = (int) $t->id();
    }
    else {
      return -1;
    }
  }
  return $term_cache[$key];
};

$in_group = function (NodeInterface $node) use ($group) {
  return (bool) $group->getRelationshipsByEntity($node, 'group_node:' . $node->bundle());
};
$add_to_group = function (NodeInterface $node, array $values = []) use ($group, $in_group) {
  if (!$in_group($node)) {
    $group->addRelationship($node, 'group_node:' . $node->bundle(), $values);
  }
};

$html = function (?string $text): string {
  $text = trim((string) $text);
  if ($text === '') {
    return '';
  }
  return preg_match('/<(p|ul|ol|div|h\d|table|blockquote)\b/i', $text) ? $text : '<p>' . nl2br($text) . '</p>';
};
$plain = function (?string $text, int $length = 255): string {
  $text = trim(preg_replace('/\s+/', ' ', Html::decodeEntities(strip_tags((string) $text))));
  return Unicode::truncate($text, $length, TRUE, TRUE);
};
// D7 printed a node's Summary under its header image. Here it leads the
// body, in a paragraph size the editor keeps (settled 2026-12-30).
$lead = function (array $d7_node) use ($fv, $plain) {
  $summary = $plain($fv($d7_node, 'field_summary'), 5000);
  return $summary !== '' ? '<p class="fs-5">' . Html::escape($summary) . "</p>\n" : '';
};
$media_of = function ($fid) use ($map_id) {
  return $fid ? $map_id('file', $fid, 'media') : NULL;
};

/**
 * Creates or updates a node the import owns; returns [node, state].
 */
$upsert = function (string $d7_type, $d7_id, int $changed, string $bundle_name, callable $values, bool $force = FALSE) use ($apply, $force_all, $map_get, $map_set, $node_storage, $count, $domain_id) {
  $force = $force || $force_all;
  $row = $map_get($d7_type, $d7_id, 'node');
  $node = $row ? $node_storage->load($row->entity_id) : NULL;
  if ($row && !$node) {
    $row = NULL;
  }
  if ($row && !$row->created_here) {
    return [$node, 'reused'];
  }
  if ($row && (int) $row->d7_changed === $changed && !$force) {
    $count("$bundle_name unchanged");
    return [$node, 'unchanged'];
  }
  $count($row ? "$bundle_name updated" : "$bundle_name created");
  if (!$apply) {
    return [$node, $row ? 'updated' : 'created'];
  }
  $data = $values();
  if (!$node) {
    $node = Node::create([
      'type' => $bundle_name,
      'uid' => 1,
      'langcode' => 'en',
      'field_domain_access' => [$domain_id],
      'field_domain_source' => $domain_id,
      'field_domain_all_affiliates' => 0,
    ]);
  }
  foreach ($data as $field => $value) {
    if ($node->hasField($field)) {
      $node->set($field, $value);
    }
  }
  $node->save();
  $map_set($d7_type, $d7_id, 'node', (int) $node->id(), $changed);
  return [$node, $row ? 'updated' : 'created'];
};

$default_sections = function () use ($etm) {
  $sections = [];
  foreach ($etm->getStorage('entity_view_display')->load('node.page.default')->getSections() as $section) {
    $sections[] = Section::fromArray($section->toArray());
  }
  return $sections;
};
$block_section = function (string $label, array $blocks) {
  $components = [];
  foreach ($blocks as $weight => $configuration) {
    $uuid = \Drupal::service('uuid')->generate();
    $component = new SectionComponent($uuid, 'blb_region_col_1', $configuration);
    $component->setWeight($weight);
    $components[$uuid] = $component;
  }
  return new Section('bootstrap_layout_builder:blb_col_1', [
    'label' => $label,
    'container_wrapper_classes' => '',
    // Must stay an array: bootstrap_styles appends to it at render.
    'container_wrapper_attributes' => [],
    'container_wrapper' => ['bootstrap_styles' => []],
    'container_wrapper_bg_color_class' => '',
    'container_wrapper_bg_media' => NULL,
    'container' => 'container',
    'section_classes' => '',
    'section_attributes' => [],
    'regions_classes' => ['blb_region_col_1' => 'd-flex flex-wrap'],
    'regions_attributes' => ['blb_region_col_1' => []],
    'breakpoints' => [],
    'layout_regions_classes' => [],
    'label_display' => 0,
    'remove_gutters' => '0',
  ], $components);
};
$set_layout = function (NodeInterface $node, array $extra_sections) use ($default_sections) {
  $list = $node->get('layout_builder__layout');
  $list->removeAllSections();
  foreach (array_merge($default_sections(), $extra_sections) as $section) {
    $list->appendSection($section);
  }
};
$people_block = function (array $type_names) use ($term) {
  return [
    'id' => 'cas_group_profiles',
    'label' => 'People listing',
    'provider' => 'osu_cas_multisite_groups',
    'label_display' => '0',
    'placement' => 'context',
    'display' => 'list',
    'membership_types' => array_values(array_filter(array_map(fn($name) => $term('membership_types', $name, FALSE), $type_names))),
    'term' => NULL,
    'grad_accept' => [],
    'all_groups' => FALSE,
    'exposed_filter' => 'none',
    'group_override' => NULL,
    'context_mapping' => [],
  ];
};
$views_block = function (string $id, string $label) {
  return [
    'id' => "views_block:$id",
    'label' => $label,
    'provider' => 'views',
    'label_display' => '0',
    'views_label' => $label,
    'items_per_page' => 'none',
    'context_mapping' => [],
    'placement' => 'context',
  ];
};

$membership_for = function (array $person) use ($fv, $membership_current, $membership_alumni) {
  $type = (string) $fv($person, 'field_person_type');
  $status = $fv($person, 'field_person_status');
  // No status on D7 means the person was on neither list; file with alumni.
  if ($status !== 'active') {
    return $membership_alumni[$type] ?? 'Alumni';
  }
  if ($type === '' && stripos((string) $fv($person, 'field_person_occupation'), 'Principal Investigator') !== FALSE) {
    return 'Principal Investigator';
  }
  return $membership_current[$type] ?? 'Associated Faculty';
};
$current_type_names = array_values(array_unique(array_merge(array_values($membership_current), ['Principal Investigator'])));
$alumni_type_names = array_values(array_unique($membership_alumni));

// ============================================================== files ====
if (in_array('files', $steps, TRUE)) {
  $portrait_only = [];
  $other_use = [];
  foreach ($bundle['nodes'] as $n) {
    foreach ($n['fields'] as $field => $items) {
      foreach ($items as $item) {
        if (isset($item['fid'])) {
          if ($field === 'field_person_portrait') {
            $portrait_only[(int) $item['fid']] = TRUE;
          }
          else {
            $other_use[(int) $item['fid']] = TRUE;
          }
        }
        foreach ($item['media_token_fids'] ?? [] as $fid) {
          $other_use[$fid] = TRUE;
        }
      }
    }
  }
  $fs = \Drupal::service('file_system');
  foreach ($files as $fid => $f) {
    if (!$f['on_disk'] || !is_file("$bundle_dir/files/{$f['path']}")) {
      $note("file $fid missing in bundle: {$f['uri']}");
      continue;
    }
    $file_id = $map_id('file', $fid, 'file');
    $file = $file_id ? File::load($file_id) : NULL;
    if (!$file) {
      $count('file created');
      if ($apply) {
        // [ ] { } * ? in a name are unreadable to ImageMagick on Acquia.
        $clean = preg_replace('/[\[\]{}*?]+/', '-', $f['path']);
        $destination = "public://labs/$lab/$clean";
        $directory = dirname($destination);
        $fs->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
        $uri = $fs->copy("$bundle_dir/files/{$f['path']}", $destination, FileExists::Replace);
        $file = File::create(['uri' => $uri, 'filename' => basename($clean), 'uid' => 1, 'status' => 1]);
        $file->setPermanent();
        $file->save();
        $map_set('file', $fid, 'file', (int) $file->id(), $f['timestamp']);
      }
    }
    elseif ($apply && is_file($file->getFileUri()) && filesize($file->getFileUri()) !== filesize("$bundle_dir/files/{$f['path']}")) {
      $count('file replaced');
      $fs->copy("$bundle_dir/files/{$f['path']}", $file->getFileUri(), FileExists::Replace);
      $file->save();
    }
    else {
      $count('file unchanged');
    }
    // Portraits go straight into the profile image field: no media.
    if (isset($portrait_only[$fid]) && !isset($other_use[$fid])) {
      continue;
    }
    if ($map_id('file', $fid, 'media')) {
      continue;
    }
    $kind = str_starts_with($f['mime'], 'image/') ? 'image' : (str_starts_with($f['mime'], 'video/') ? 'local_video' : (str_starts_with($f['mime'], 'audio/') ? 'audio' : 'document'));
    $count("media created: $kind");
    if ($apply && $file) {
      $values = ['bundle' => $kind, 'name' => $f['filename'], 'uid' => 1, 'status' => 1];
      if ($kind === 'image') {
        $values['field_media_image'] = ['target_id' => $file->id(), 'alt' => $plain($f['alt'], 512), 'title' => $plain($f['title'], 1024)];
        $values['field_media_caption'] = $plain($f['caption']);
      }
      else {
        $values['field_media_file'] = ['target_id' => $file->id()];
      }
      $media = Media::create($values);
      $media->save();
      $map_set('file', $fid, 'media', (int) $media->id(), $f['timestamp']);
    }
  }
}

// Files the text links to by address: copied and kept as managed files.
if (in_array('files', $steps, TRUE)) {
  foreach ($bundle['linked_files'] ?? [] as $relative) {
    $key = md5($relative);
    if ($map_id('linked_file', $key, 'file') || !is_file("$bundle_dir/files/$relative")) {
      continue;
    }
    $count('linked file created');
    if ($apply) {
      $clean = preg_replace('/[\[\]{}*?]+/', '-', $relative);
      $destination = "public://labs/$lab/$clean";
      $directory = dirname($destination);
      $fs->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $uri = $fs->copy("$bundle_dir/files/$relative", $destination, FileExists::Replace);
      $file = File::create(['uri' => $uri, 'filename' => basename($clean), 'uid' => 1, 'status' => 1]);
      $file->setPermanent();
      $file->save();
      $map_set('linked_file', $key, 'file', (int) $file->id());
    }
  }
}

// =========================================================== profiles ====
if (in_array('profiles', $steps, TRUE)) {
  $by_email = [];
  $by_name = [];
  $query = $db->select('node_field_data', 'n')->fields('n', ['nid', 'title'])->condition('n.type', 'osu_profile');
  $query->leftJoin('node__field_profile_email', 'e', 'e.entity_id = n.nid');
  $query->leftJoin('node__field_profile_first_name', 'f', 'f.entity_id = n.nid');
  $query->leftJoin('node__field_profile_last_name', 'l', 'l.entity_id = n.nid');
  $query->addField('e', 'field_profile_email_value', 'email');
  $query->addField('f', 'field_profile_first_name_value', 'first');
  $query->addField('l', 'field_profile_last_name_value', 'last');
  $query->orderBy('n.nid');
  $norm = fn($s) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $s)));
  foreach ($query->execute() as $row) {
    if ($row->email) {
      $by_email[$norm($row->email)] ??= (int) $row->nid;
    }
    $by_name[$norm($row->title)] ??= (int) $row->nid;
    $by_name[$norm("$row->first $row->last")] ??= (int) $row->nid;
  }
  foreach ($bundle['nodes'] as $person) {
    if ($person['type'] !== 'person') {
      continue;
    }
    $nid = $person['nid'];
    $first = trim((string) $fv($person, 'field_person_first_name'));
    $last = trim((string) $fv($person, 'field_person_last_name'));
    if ($first === '' && $last === '') {
      $note("person $nid skipped: no name (\"{$person['title']}\")");
      $count('person skipped: empty');
      continue;
    }
    $name = trim(preg_replace('/\s+/', ' ', "$first $last"));
    $email = trim((string) $fv($person, 'field_person_email', 'email'));
    $membership = $membership_for($person);
    $membership_tid = $term('membership_types', $membership, FALSE);
    if (!$membership_tid) {
      $note("membership type \"$membership\" not found (person $nid)");
    }
    $relationship_values = $membership_tid ? ['field_membership_type' => [$membership_tid]] : [];

    $row = $map_get('node', $nid, 'node');
    $existing = NULL;
    if (!$row) {
      // Not imported yet: look for a profile to reuse.
      if ($email !== '' && isset($by_email[$norm($email)])) {
        $existing = $by_email[$norm($email)];
        $count('profile reused: email match');
      }
      elseif (isset($by_name[$norm($name)]) || isset($by_name[$norm($person['title'])])) {
        $candidate = $by_name[$norm($name)] ?? $by_name[$norm($person['title'])];
        $decision = $name_matches[$nid] ?? NULL;
        if ($decision === NULL) {
          $note("person $nid \"$name\" PENDING: same name as profile $candidate; add a decision to \$name_matches");
          $count('person pending: name-only match');
          continue;
        }
        if ($decision !== 'new') {
          $existing = (int) $decision;
          $count('profile reused: confirmed name match');
        }
      }
    }
    if (!$existing && $row && !$row->created_here) {
      $existing = (int) $row->entity_id;
    }
    if ($existing) {
      if ($apply && ($profile = $node_storage->load($existing))) {
        // A reused profile keeps its fields and its source domain. It gains
        // the lab domain, without which the lab's People listing leaves it
        // out and its page answers 403 on the lab hostname.
        $domains = array_column($profile->get('field_domain_access')->getValue(), 'target_id');
        if (!in_array($domain_id, $domains, TRUE)) {
          $profile->get('field_domain_access')->appendItem($domain_id);
          $profile->save();
          $count('profile reused: lab domain added');
        }
        $add_to_group($profile, $relationship_values);
        $map_set('node', $nid, 'node', $existing, $person['changed'], 0);
      }
      continue;
    }

    [$profile, $state] = $upsert('node', $nid, $person['changed'], 'osu_profile', function () use ($person, $fv, $files, $map_id, $first, $last, $name, $email, $html, $plain, $etm) {
      $values = [
        'title' => $name,
        'status' => 1,
        'created' => $person['created'],
        'field_profile_first_name' => $first,
        'field_profile_last_name' => $last,
        'field_profile_email' => $email,
        'field_profile_primary_title' => $plain($fv($person, 'field_person_occupation')),
        'field_profile_office_phone' => $plain($fv($person, 'field_person_phone'), 64),
        'field_profile_fac_specialty' => $plain($fv($person, 'field_person_specialty')),
        'field_profile_biography' => ['value' => $html($fv($person, 'field_person_biography')), 'format' => 'profile_html'],
        'field_profile_personal_links' => [],
        'field_profile_image' => [],
      ];
      // A specialty too long for the one-line field is kept whole in the bio.
      $specialty = trim((string) $fv($person, 'field_person_specialty'));
      if (mb_strlen($plain($specialty, 100000)) > 255) {
        $values['field_profile_fac_specialty'] = '';
        $values['field_profile_biography']['value'] = trim($values['field_profile_biography']['value'] . "\n<h3>Specialty</h3>\n" . $html($specialty));
      }
      foreach ($person['fields']['field_person_links'] ?? [] as $link) {
        if (preg_match('#^https?://#i', (string) $link['url'])) {
          $values['field_profile_personal_links'][] = ['uri' => $link['url'], 'title' => Unicode::truncate((string) ($link['title'] ?: $link['url']), 255)];
        }
      }
      $portrait = $map_id('file', $fv($person, 'field_person_portrait', 'fid'), 'file');
      if ($portrait) {
        $values['field_profile_image'] = ['target_id' => $portrait, 'alt' => "Portrait of $name"];
      }
      if ($email !== '') {
        $account = current($etm->getStorage('user')->loadByProperties(['mail' => $email]));
        if ($account) {
          $values['field_profile_user'] = $account->id();
        }
      }
      return $values;
    });
    if ($apply && $profile) {
      $add_to_group($profile, $relationship_values);
    }
  }
}

// ======================================================= publications ====
if (in_array('publications', $steps, TRUE)) {
  $doi_norm = function (?string $doi) {
    $doi = (string) $doi;
    $at = strpos($doi, '10.');
    return $at === FALSE ? '' : mb_strtolower(trim(substr($doi, $at)));
  };
  $by_doi = [];
  $by_title = [];
  $query = $db->select('node_field_data', 'n')->fields('n', ['nid', 'title'])->condition('n.type', 'publications');
  $query->leftJoin('node__field_pub_doi', 'd', 'd.entity_id = n.nid');
  $query->addField('d', 'field_pub_doi_uri', 'doi');
  $query->orderBy('n.nid');
  $imported = array_map(fn($r) => (int) $r->entity_id, array_filter(array_map(fn($types) => $types['node'] ?? NULL, $map_cache['node'] ?? [])));
  foreach ($query->execute() as $row) {
    if ($d = $doi_norm($row->doi)) {
      $by_doi[$d] ??= (int) $row->nid;
    }
    $by_title[mb_strtolower(trim($row->title))] ??= (int) $row->nid;
  }
  $pi_profile = NULL;
  $pi = $db->select('node__field_profile_email', 'e')->fields('e', ['entity_id'])->condition('field_profile_email_value', $cfg['pi_mail'])->orderBy('entity_id')->execute()->fetchField();
  $pi_profile = $pi ? (int) $pi : NULL;

  foreach ($bundle['nodes'] as $pub) {
    if ($pub['type'] !== 'biblio') {
      continue;
    }
    $nid = $pub['nid'];
    $b = $pub['biblio'];
    if (!$map_get('node', $nid, 'node')) {
      $existing = NULL;
      $d = $doi_norm($b['doi'] ?? '');
      if ($d && isset($by_doi[$d])) {
        $existing = $by_doi[$d];
        $count('publication reused: DOI match');
      }
      elseif (isset($by_title[mb_strtolower(trim($pub['title']))])) {
        $existing = $by_title[mb_strtolower(trim($pub['title']))];
        $count('publication reused: title match');
      }
      if ($existing) {
        if ($apply) {
          $node = $node_storage->load($existing);
          // Keep the existing alias: both saves below would otherwise let
          // Pathauto refile the node under this group's path.
          $state = \Drupal::keyValue('pathauto_state.node');
          $before = $state->get($existing);
          $state->set($existing, PathautoState::SKIP);
          $domains = array_column($node->get('field_domain_access')->getValue(), 'target_id');
          if (!in_array($domain_id, $domains, TRUE)) {
            $node->get('field_domain_access')->appendItem($domain_id);
            $node->path->pathauto = PathautoState::SKIP;
            $node->save();
          }
          $add_to_group($node);
          $before === NULL ? $state->delete($existing) : $state->set($existing, $before);
          $map_set('node', $nid, 'node', $existing, $pub['changed'], 0);
        }
        continue;
      }
    }
    [$node, $state] = $upsert('node', $nid, $pub['changed'], 'publications', function () use ($pub, $b, $fv, $term, $html, $plain, $doi_norm, $pi_profile, $note) {
      $authors = [];
      $editors = [];
      foreach ($b['contributors'] as $c) {
        $tid = $term('publication_authors', (string) $c['name']);
        if ($tid && $tid > 0) {
          if ((int) $c['category'] === 2) {
            $editors[] = $tid;
          }
          else {
            $authors[] = $tid;
          }
        }
      }
      $keywords = array_values(array_filter(array_map(fn($word) => $term('publication_keywords', $word), $b['keywords'])));
      $year = (int) ($b['year'] ?? 0);
      if ($year && ($year < 1800 || $year > 2100)) {
        $note("publication {$pub['nid']}: year $year (Biblio in-press marker) left empty");
        $year = 0;
      }
      $is_journal = ($b['type_name'] ?? '') === 'Journal Article';
      $doi = $doi_norm($b['doi'] ?? '');
      $url = trim((string) ($b['url'] ?? ''));
      $abstract = $html($b['abst_e'] ?? '');
      $body = $html($fv($pub, 'body'));
      return [
        'title' => Unicode::truncate($pub['title'], 255),
        'status' => 1,
        'created' => $pub['created'],
        'field_pub_type' => $term('publication_type', (string) ($b['type_name'] ?? ''), FALSE),
        'field_pub_year_publication' => $year ?: NULL,
        'field_pub_journal' => $is_journal ? $plain($b['secondary_title'] ?? '') : '',
        'field_pub_book_title' => $is_journal ? '' : $plain($b['secondary_title'] ?? ''),
        'field_pub_series_title' => $plain($b['tertiary_title'] ?? ''),
        'field_pub_volume' => $plain($b['volume'] ?? ''),
        'field_pub_issue' => $plain($b['issue'] ?? ''),
        'field_pub_pages' => $plain($b['pages'] ?? ''),
        'field_pub_publisher' => $plain($b['publisher'] ?? ''),
        'field_pub_publisher_city' => $plain($b['place_published'] ?? ''),
        'field_pub_isbn' => $plain($b['isbn'] ?? ''),
        'field_pub_issn' => $plain($b['issn'] ?? ''),
        'field_pub_doi' => $doi ? ['uri' => "https://dx.doi.org/$doi", 'title' => $doi] : [],
        'field_pub_url' => preg_match('#^https?://\S+$#i', $url) ? ['uri' => $url] : [],
        'field_pub_abstract' => $abstract !== '' ? ['value' => $abstract, 'format' => 'full_html'] : [],
        'body' => $body !== '' ? ['value' => $body, 'format' => 'full_html'] : [],
        'field_pub_authors' => $authors,
        'field_pub_editors' => $editors,
        'field_pub_keywords' => $keywords,
        'field_pub_osu_profile' => $pi_profile ? [$pi_profile] : [],
      ];
    });
    if ($apply && $node) {
      $add_to_group($node);
    }
  }
}

// =========================================================== projects ====
if (in_array('projects', $steps, TRUE)) {
  $role_labels = $bundle['list_labels']['field_fc_projectmem_role'] ?? [];
  foreach ($bundle['nodes'] as $project) {
    if ($project['type'] !== 'project') {
      continue;
    }
    // Members move with the people, so a profile imported later refreshes it.
    $member_state = implode(',', array_map(fn($m) => $map_id('node', $m['fields']['field_fc_projectmem_onsite'][0]['target_id'] ?? 0, 'node') ?? 0, $project['fields']['field_project_members'] ?? []));
    $stamp = $project['changed'];
    $row = $map_get('node', $project['nid'], 'node');
    $force = $row && $map_id('members', $project['nid'], 'state') !== crc32($member_state) % 100000000;
    [$node, $state] = $upsert('node', $project['nid'], $stamp, 'project', function () use ($project, $fv, $html, $plain, $lead, $media_of, $map_id, $files, $role_labels) {
      $body = $html($fv($project, 'field_description'));
      // Decision C: the map is dropped; the location becomes a line of text.
      foreach ($project['fields']['field_location'] ?? [] as $item) {
        $l = $item['location'] ?? [];
        $place = implode(', ', array_filter([$l['name'] ?? '', $l['street'] ?? '', $l['city'] ?? '', $l['province'] ?? '', ($l['country'] ?? '') !== 'US' ? ($l['country'] ?? '') : '']));
        $coordinates = ((float) ($l['latitude'] ?? 0) || (float) ($l['longitude'] ?? 0)) ? round((float) $l['latitude'], 4) . ', ' . round((float) $l['longitude'], 4) : '';
        $text = trim($place . ($place && $coordinates ? ' (' . $coordinates . ')' : $coordinates));
        if ($text !== '') {
          $body .= "\n<p><strong>Location:</strong> " . Html::escape($text) . '</p>';
        }
      }
      $leaders = [];
      $members = [];
      $partners = [];
      foreach ($project['fields']['field_project_members'] ?? [] as $member) {
        $f = $member['fields'];
        $role = $f['field_fc_projectmem_role'][0]['value'] ?? '';
        $role_label = $role_labels[$role] ?? '';
        $target = $f['field_fc_projectmem_onsite'][0]['target_id'] ?? NULL;
        $profile = $target ? $map_id('node', $target, 'node') : NULL;
        if ($profile) {
          if ($role === 'pi') {
            $leaders[$profile] = $profile;
          }
          else {
            $members[$profile] = $profile;
          }
          continue;
        }
        // No profile: an outside collaborator, or a person not imported.
        $name = $f['field_fc_projectmem_ink'][0]['title'] ?? ($f['field_fc_projectmem_onsite'][0]['node']['title'] ?? '');
        $url = $f['field_fc_projectmem_ink'][0]['url'] ?? '';
        if ($name === '' && $url === '') {
          continue;
        }
        $label = Html::escape($name ?: $url);
        $partners[] = '<li>' . (preg_match('#^https?://#i', $url) ? '<a href="' . Html::escape($url) . '">' . $label . '</a>' : $label)
          . ($role_label ? ' (' . Html::escape(str_replace('Principle', 'Principal', $role_label)) . ')' : '') . '</li>';
      }
      $members = array_diff_key($members, $leaders);
      $media = [];
      $documents = [];
      foreach ($project['fields']['field_media'] ?? [] as $item) {
        $mid = $media_of($item['fid']);
        if (!$mid) {
          continue;
        }
        $mime = $files[$item['fid']]['mime'] ?? '';
        if (str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/')) {
          $media[] = $mid;
        }
        else {
          // The project media field takes no documents: embed them instead.
          $documents[] = (int) $item['fid'];
        }
      }
      foreach ($documents as $fid) {
        $body .= "\n<p>[[{\"fid\":\"$fid\",\"type\":\"media\"}]]</p>";
      }
      $image = $media_of($fv($project, 'field_header_image', 'fid'));
      $funding = $html($fv($project, 'field_project_funding'));
      return [
        'title' => Unicode::truncate($project['title'], 255),
        'status' => 1,
        'created' => $project['created'],
        'body' => ['value' => $lead($project) . $body, 'summary' => $plain($fv($project, 'field_summary'), 600), 'format' => 'full_html'],
        'field_project_funding_source' => $funding !== '' ? ['value' => $funding, 'format' => 'full_html'] : [],
        'field_project_image' => $image ? [$image] : [],
        'field_project_thumbnail' => $image ? [$image] : [],
        'field_project_media' => $media,
        'field_project_leader' => array_values($leaders),
        'field_project_member' => array_values($members),
        'field_project_partners' => $partners ? ['value' => "<ul>\n" . implode("\n", $partners) . "\n</ul>", 'format' => 'full_html'] : [],
        'field_project_status' => 1,
      ];
    }, $force);
    if ($apply && $node) {
      $add_to_group($node);
      // Not an entity: a checksum of the member list, kept under entity type
      // 'state' so nothing mistakes it for one.
      $map_set('members', $project['nid'], 'state', crc32($member_state) % 100000000);
    }
  }
}

// ============================================================ stories ====
if (in_array('stories', $steps, TRUE)) {
  foreach ($bundle['nodes'] as $news) {
    if ($news['type'] !== 'news') {
      continue;
    }
    [$node, $state] = $upsert('node', $news['nid'], $news['changed'], 'story', function () use ($news, $fv, $html, $plain, $lead, $media_of) {
      $image = $media_of($fv($news, 'field_header_image', 'fid'));
      // D7 "Add to features" put the post in the home-page slideshow. On D10
      // the group's rotating banner shows promoted feature stories.
      $featured = (int) $fv($news, 'field_feature_post') === 1;
      return [
        'title' => Unicode::truncate($news['title'], 255),
        'status' => 1,
        'created' => $news['created'],
        'promote' => $featured ? 1 : 0,
        'field_story_category' => $featured ? ['feature_story'] : [],
        'body' => ['value' => $lead($news) . $html($fv($news, 'body')), 'summary' => $plain($fv($news, 'field_summary') ?: $fv($news, 'body', 'summary'), 600), 'format' => 'full_html'],
        'field_osu_story_cover_image' => $image ? [$image] : [],
        'field_story_publish_date' => gmdate('Y-m-d', $news['created']),
      ];
    });
    if ($apply && $node) {
      $add_to_group($node);
    }
  }
}

// ============================================================== pages ====
if (in_array('pages', $steps, TRUE)) {
  $has = fn(string $type) => (bool) array_filter($bundle['nodes'], fn($n) => $n['type'] === $type);
  $has_featured_news = (bool) array_filter($bundle['nodes'], fn($n) => $n['type'] === 'news' && (int) $fv($n, 'field_feature_post') === 1);
  $has_alumni = (bool) array_filter($bundle['nodes'], fn($n) => $n['type'] === 'person' && $fv($n, 'field_person_status') !== 'active' && trim((string) $fv($n, 'field_person_last_name')) !== '');
  foreach ($bundle['nodes'] as $page) {
    if (!in_array($page['type'], ['page', 'home_page', 'person_list', 'biblio_list', 'project_list'], TRUE)) {
      continue;
    }
    $type = $page['type'];
    $extra_html = '';
    $sections = [];
    if ($type === 'person_list') {
      $sections[] = $block_section('people (context)', [$people_block($current_type_names)]);
    }
    elseif ($type === 'biblio_list') {
      $sections[] = $block_section('views (context)', [$views_block('publications_by_group-list', 'Publications')]);
    }
    elseif ($type === 'project_list') {
      // Decision D: where a lab sorts its projects by topic, the page lists
      // them under topic headings; otherwise the group projects listing.
      $topics = [];
      foreach ($bundle['nodes'] as $n) {
        if ($n['type'] === 'project') {
          foreach ($n['fields']['field_project_tags'] ?? [] as $tag) {
            if (($tag['term'] ?? '') !== '' && $tag['term'] !== 'All Labs') {
              $topics[$tag['term']][$n['nid']] = $n['title'];
            }
          }
        }
      }
      if (count($topics) > 1) {
        ksort($topics);
        foreach ($topics as $topic => $projects) {
          asort($projects);
          $extra_html .= "\n<h2>" . Html::escape($topic) . "</h2>\n<ul>";
          foreach ($projects as $project_nid => $title) {
            // Resolved to the project's D10 path by the text step.
            $extra_html .= "\n<li><a href=\"labs-node:$project_nid\">" . Html::escape($title) . '</a></li>';
          }
          $extra_html .= "\n</ul>";
        }
      }
      else {
        $sections[] = $block_section('views (context)', [$views_block('projects-active', 'Projects')]);
      }
    }
    elseif ($type === 'home_page') {
      $blocks = [];
      if ($has('news')) {
        $blocks[] = ['id' => 'cas_group_news', 'label' => 'News', 'provider' => 'osu_cas_multisite_groups', 'label_display' => 'visible', 'display' => 'teasers', 'items' => 5, 'spotlight' => FALSE, 'term' => NULL, 'group_override' => NULL, 'context_mapping' => []];
      }
      // No projects listing on the home page (settled 2026-12-29).
      if ($blocks) {
        $sections[] = $block_section('news (context)', $blocks);
      }
    }
    [$node, $state] = $upsert('node', $page['nid'], $page['changed'], 'page', function () use ($page, $type, $fv, $html, $plain, $lead, $media_of, $extra_html) {
      $image = $media_of($fv($page, 'field_header_image', 'fid'));
      return [
        'title' => Unicode::truncate($page['title'], 255),
        // The People landing pages come over published (settled 2026-12-29).
        'status' => 1,
        'created' => $page['created'],
        'body' => ['value' => $lead($page) . $html($fv($page, 'body')) . $extra_html, 'summary' => $plain($fv($page, 'field_summary') ?: $fv($page, 'body', 'summary'), 600), 'format' => 'full_html'],
        'field_page_banner_image' => $image ? [$image] : [],
      ];
    });
    if ($apply && $node && in_array($state, ['created', 'updated'], TRUE)) {
      // The layout is laid down once; a later run leaves an editor's layout
      // changes alone.
      if ($sections && $state === 'created') {
        $set_layout($node, $sections);
        $node->save();
      }
      $add_to_group($node);
    }
    // Work on the stored node from here on, not the object from before it
    // joined the group.
    if ($apply && $node) {
      $node = $etm->getStorage('node')->loadUnchanged($node->id());
      $add_to_group($node);
    }
    // The rotating banner of featured news goes at the top of the home page
    // of a lab that has featured news. Added once, whenever it is missing,
    // so it also reaches a home page imported before this was decided.
    if ($type === 'home_page' && $has_featured_news) {
      $has_banner = FALSE;
      if ($node) {
        foreach ($node->get('layout_builder__layout')->getSections() as $section) {
          foreach ($section->getComponents() as $component) {
            $has_banner = $has_banner || $component->getPluginId() === 'views_block:feature_stories-banner';
          }
        }
      }
      if (!$has_banner) {
        $count('home page banner added');
        if ($apply && $node) {
          $banner = ['label' => '', 'views_label' => ''] + $views_block('feature_stories-banner', '');
          $list = $node->get('layout_builder__layout');
          if (!count($list->getSections())) {
            $set_layout($node, []);
          }
          $list->insertSection(0, $block_section('featured news banner (context)', [$banner]));
          $node->save();
          // Saving a node object loaded before it joined the group drops the
          // relationship: put it back.
          $add_to_group($node);
        }
      }
    }
    // The D7 header image sits in the banner image field, which the page
    // display keeps hidden: pages show it through a block at the top of
    // their own layout. Added once, whenever it is missing.
    if ($fv($page, 'field_header_image', 'fid') && $media_of($fv($page, 'field_header_image', 'fid'))) {
      $banner_id = 'field_block:node:page:field_page_banner_image';
      $has_image_block = FALSE;
      if ($node) {
        foreach ($node->get('layout_builder__layout')->getSections() as $section) {
          foreach ($section->getComponents() as $component) {
            $has_image_block = $has_image_block || $component->getPluginId() === $banner_id;
          }
        }
      }
      if (!$has_image_block) {
        $count('page banner image block added');
        if ($apply && $node) {
          $list = $node->get('layout_builder__layout');
          if (!count($list->getSections())) {
            $set_layout($node, []);
          }
          $section = $block_section('banner image', [[
            'id' => $banner_id,
            'label' => 'Banner image',
            'label_display' => '0',
            'provider' => 'layout_builder',
            'formatter' => [
              'label' => 'hidden',
              'type' => 'entity_reference_entity_view',
              'settings' => ['view_mode' => 'page_banner'],
              'third_party_settings' => [],
            ],
            'context_mapping' => ['entity' => 'layout_builder.entity', 'view_mode' => 'view_mode'],
          ]]);
          // Full width, as on the platform's other banner pages.
          $section->setLayoutSettings(['container' => 'w-100', 'remove_gutters' => '1', 'regions_classes' => ['blb_region_col_1' => '']] + $section->getLayoutSettings());
          $list->insertSection(0, $section);
          $node->save();
          $add_to_group($node);
        }
      }
    }
  }
  // Decision A: one generated alumni page per lab.
  if ($has_alumni) {
    [$node, $state] = $upsert('generated', 'alumni', 1, 'page', fn() => [
      'title' => 'Lab alumni',
      'status' => 1,
      'body' => ['value' => '', 'format' => 'full_html'],
    ]);
    if ($apply && $node && $state === 'created') {
      $set_layout($node, [$block_section('people (context)', [$people_block($alumni_type_names)])]);
      $node->save();
      $add_to_group($node);
    }
  }
}

// =============================================================== text ====
$d10_path = function (int $d7_nid) use ($map_id) {
  $nid = $map_id('node', $d7_nid, 'node');
  return $nid ? \Drupal::service('path_alias.manager')->getAliasByPath("/node/$nid") : NULL;
};
if (in_array('text', $steps, TRUE)) {
  $alias_to_nid = [];
  foreach ($bundle['nodes'] as $n) {
    foreach (array_filter(array_merge([$n['alias']], $n['other_aliases'])) as $alias) {
      $alias_to_nid[mb_strtolower(trim($alias, '/'))] = $n['nid'];
    }
  }
  foreach ($bundle['redirects'] as $r) {
    $alias_to_nid[mb_strtolower(trim($r['source'], '/'))] ??= $r['nid'];
  }
  $host = preg_quote($bundle['meta']['hostname'], '#');
  $media_storage = $etm->getStorage('media');
  $rewrite = function (string $text) use ($map_id, $media_storage, $alias_to_nid, $d10_path, $host, $count, $note, $bundle) {
    // D7 media tokens.
    $text = preg_replace_callback('/\[\[(\{.*?\})\]\]/s', function ($m) use ($map_id, $media_storage, $count, $note) {
      $token = json_decode($m[1], TRUE);
      $mid = isset($token['fid']) ? $map_id('file', (int) $token['fid'], 'media') : NULL;
      $media = $mid ? $media_storage->load($mid) : NULL;
      if (!$media) {
        $note('media token left in place: fid ' . ($token['fid'] ?? '?'));
        $count('media token unresolved');
        return $m[0];
      }
      $count('media token rewritten');
      $attributes = ' data-entity-type="media" data-entity-uuid="' . $media->uuid() . '" data-view-mode="default"';
      $alt = $token['attributes']['alt'] ?? ($token['fields']['field_file_image_alt_text[und][0][value]'] ?? '');
      if (is_string($alt) && trim($alt) !== '') {
        $attributes .= ' alt="' . Html::escape(trim($alt)) . '"';
      }
      if (preg_match('/width:\s*(\d+)px/', (string) ($token['attributes']['style'] ?? ''), $w) || !empty($token['attributes']['width']) && preg_match('/^(\d+)/', (string) $token['attributes']['width'], $w)) {
        $attributes .= ' style="width: ' . $w[1] . 'px"';
      }
      if (preg_match('/float:\s*(left|right)/', (string) ($token['attributes']['style'] ?? ''), $f)) {
        $attributes .= ' data-align="' . $f[1] . '"';
      }
      return "<drupal-media$attributes></drupal-media>";
    }, $text);
    // Files linked by their old address.
    $text = preg_replace_callback('#((?:href|src)=")(?:https?://[^/"]+)?/sites/labs7/files/([^"?\#]+)#i', function ($m) use ($map_id, $bundle, $count) {
      $relative = urldecode($m[2]);
      $file_id = $map_id('linked_file', md5($relative), 'file');
      if (!$file_id) {
        $managed = current(array_filter($bundle['files'], fn($f) => $f['path'] === $relative));
        $file_id = $managed ? $map_id('file', $managed['fid'], 'file') : NULL;
      }
      $file = $file_id ? File::load($file_id) : NULL;
      if (!$file) {
        $GLOBALS['labs_unresolved_links'][] = $m[0] . '"';
        $count('file link unresolved');
        return $m[0];
      }
      $count('file link rewritten');
      return $m[1] . \Drupal::service('file_url_generator')->generateString($file->getFileUri());
    }, $text);
    // A token alone in an inline wrapper would nest a block in a paragraph.
    $text = preg_replace('#<p>\s*(<drupal-media[^>]*></drupal-media>)\s*</p>#', '$1', $text);
    // Links to the lab's own D7 hostname, to node/N and the generated
    // labs-node: placeholders.
    $text = preg_replace_callback('#(href=")(?:https?://' . $host . ')?/?([^"\#?]*)([^"]*")#i', function ($m) use ($alias_to_nid, $d10_path, $count, $host) {
      $is_own = (bool) preg_match('#^href="https?://' . $host . '#i', $m[0]);
      $path = urldecode($m[2]);
      $nid = NULL;
      if (preg_match('#^labs-node:(\d+)$#', $path, $p)) {
        $nid = (int) $p[1];
      }
      elseif (preg_match('#^node/(\d+)$#', $path, $p) && ($is_own || str_starts_with($m[0], 'href="/node/') || str_starts_with($m[0], 'href="node/'))) {
        $nid = (int) $p[1];
      }
      elseif ($is_own) {
        $nid = $alias_to_nid[mb_strtolower(trim($path, '/'))] ?? NULL;
        if ($path === '' || $path === '/') {
          $count('own-host link -> group home');
          return $m[1] . '/' . $GLOBALS['labs_group_path'] . $m[3];
        }
      }
      else {
        return $m[0];
      }
      $new = $nid ? $d10_path($nid) : NULL;
      if (!$new) {
        if ($is_own || str_starts_with($path, 'labs-node:')) {
          $count('own-host link unresolved');
          $GLOBALS['labs_unresolved_links'][] = $m[0];
        }
        return $m[0];
      }
      $count('link rewritten');
      return $m[1] . $new . $m[3];
    }, $text);
    return $text;
  };
  $GLOBALS['labs_group_path'] = $group_path;
  $GLOBALS['labs_unresolved_links'] = [];
  $text_fields = ['body', 'field_profile_biography', 'field_project_funding_source', 'field_project_partners', 'field_pub_abstract'];
  foreach ($map_cache['node'] ?? [] as $d7_nid => $types) {
    $row = $types['node'] ?? NULL;
    if (!$row || !$row->created_here || !($node = $node_storage->load($row->entity_id))) {
      continue;
    }
    $dirty = FALSE;
    foreach ($text_fields as $field) {
      if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
        continue;
      }
      $value = $node->get($field)->value;
      if (!str_contains($value, '[[{') && !str_contains($value, '/sites/labs7/files/') && !preg_match('#href="(https?://' . $host . '|/?node/\d|labs-node:)#i', $value)) {
        continue;
      }
      $new = $rewrite($value);
      if ($new !== $value) {
        $dirty = TRUE;
        if ($apply) {
          $item = $node->get($field)->first()->getValue();
          $item['value'] = $new;
          $node->set($field, $item);
        }
      }
    }
    if ($dirty) {
      $count('node text rewritten');
      if ($apply) {
        $node->save();
      }
    }
  }
  foreach (array_unique($GLOBALS['labs_unresolved_links']) as $link) {
    $note("link left as it is: $link");
  }
}

// =============================================================== menu ====
if (in_array('menu', $steps, TRUE)) {
  $menu_id = $map_id('menu', "menu-$lab", 'group_content_menu');
  if (!$menu_id) {
    $note('no group menu in the map; menu step skipped');
  }
  else {
    $menu_name = "group_menu_link_content-$menu_id";
    $link_storage = $etm->getStorage('menu_link_content');
    $seen = [];
    $uuid_of = [];
    $nested = [];
    $links = $bundle['menu'];
    // Decision A: the alumni page sits under People.
    $alumni_nid = $map_id('generated', 'alumni', 'node');
    $people = current(array_filter($links, fn($l) => $l['nid'] && ($d7[$l['nid']]['type'] ?? '') === 'person_list'));
    if ($alumni_nid && $people) {
      $links[] = ['mlid' => 'alumni', 'plid' => $people['mlid'], 'title' => 'Lab alumni', 'path' => 'generated', 'nid' => NULL, 'd10_nid' => $alumni_nid, 'hidden' => 0, 'external' => 0, 'expanded' => 0, 'weight' => 50, 'depth' => $people['depth'] + 1];
    }
    usort($links, fn($a, $b) => [$a['depth'], $a['weight']] <=> [$b['depth'], $b['weight']]);
    foreach ($links as $l) {
      $target = $l['d10_nid'] ?? ($l['nid'] ? $map_id('node', $l['nid'], 'node') : NULL);
      if ($l['nid'] || isset($l['d10_nid'])) {
        if (!$target) {
          $note("menu link \"{$l['title']}\" skipped: {$l['path']} is not imported");
          $count('menu link skipped');
          continue;
        }
        $uri = "entity:node/$target";
      }
      elseif ($l['path'] === 'project/map') {
        // Decision C.
        $count('menu link dropped: project map');
        continue;
      }
      elseif ($l['external'] && preg_match('#^https?://#i', $l['path'])) {
        $uri = $l['path'];
      }
      elseif ($l['path'] === '<front>') {
        $uri = 'internal:/' . $group_path;
      }
      else {
        $note("menu link \"{$l['title']}\" skipped: path {$l['path']}");
        $count('menu link skipped');
        continue;
      }
      $parent_uuid = $l['plid'] ? ($uuid_of[$l['plid']] ?? NULL) : NULL;
      if ($l['plid'] && !$parent_uuid && $apply) {
        $note("menu link \"{$l['title']}\": parent not imported, placed at top level");
      }
      $values = [
        'title' => Unicode::truncate($l['title'], 255),
        'link' => ['uri' => $uri],
        'menu_name' => $menu_name,
        'parent' => $parent_uuid ? "menu_link_content:$parent_uuid" : '',
        'weight' => $l['weight'],
        'enabled' => !$l['hidden'],
        'expanded' => (bool) $l['expanded'] || in_array($l['mlid'], array_column($links, 'plid')),
      ];
      $seen[(string) $l['mlid']] = TRUE;
      $existing_id = $map_id('mlid', $l['mlid'], 'menu_link_content');
      $link = $existing_id ? $link_storage->load($existing_id) : NULL;
      $count($link ? 'menu link kept' : 'menu link created');
      if ($apply) {
        if (!$link) {
          $link = $link_storage->create($values);
          $link->save();
          $map_set('mlid', $l['mlid'], 'menu_link_content', (int) $link->id());
        }
        else {
          $changed = FALSE;
          foreach (['title', 'parent', 'weight', 'enabled', 'expanded'] as $key) {
            if ($link->get($key)->value != $values[$key]) {
              $link->set($key, $values[$key]);
              $changed = TRUE;
            }
          }
          if ($link->link->uri !== $uri) {
            $link->set('link', ['uri' => $uri]);
            $changed = TRUE;
          }
          if ($changed) {
            $link->save();
          }
        }
        $uuid_of[$l['mlid']] = $link->uuid();
      }
      if ($l['plid'] && $target) {
        $nested[] = $target;
      }
    }
    // Links gone from the D7 menu since the last run.
    foreach ($map_cache['mlid'] ?? [] as $mlid => $types) {
      if (!isset($seen[(string) $mlid]) && isset($types['menu_link_content'])) {
        $count('menu link removed');
        if ($apply) {
          if ($gone = $link_storage->load($types['menu_link_content']->entity_id)) {
            $gone->delete();
          }
          $map_delete('mlid', $mlid, 'menu_link_content');
        }
      }
    }
    // Home page: group field, alias at the Group Path, domain front page.
    $home = $bundle['meta']['front_nid'] ? $map_id('node', $bundle['meta']['front_nid'], 'node') : NULL;
    if (!$home) {
      $note('no home page imported: group home, alias and front page not set');
    }
    else {
      $count('home page set');
      if ($apply) {
        $home_node = $node_storage->load($home);
        if ($home_node->path->alias !== "/$group_path") {
          $home_node->set('path', ['alias' => "/$group_path", 'pathauto' => PathautoState::SKIP]);
          $home_node->save();
        }
        if ((int) $group->get('field_group_home_page')->target_id !== $home) {
          $group->set('field_group_home_page', $home);
          $group->save();
        }
        $collection = \Drupal::service('config.storage')->createCollection("domain.$domain_id");
        $site = $collection->read('system.site') ?: [];
        if (($site['page']['front'] ?? NULL) !== "/node/$home") {
          $site['page'] = ['403' => $site['page']['403'] ?? '', '404' => $site['page']['404'] ?? '', 'front' => "/node/$home"];
          $collection->write('system.site', $site);
          \Drupal::service('cache.config')->deleteAll();
          \Drupal::configFactory()->reset('system.site');
          $note("domain.$domain_id:system.site front page set to /node/$home (rebuild caches)");
        }
      }
    }
    // Pathauto files a nested page under its menu parent: now that the links
    // exist, save those nodes once so their alias settles.
    if ($apply) {
      foreach (array_unique($nested) as $nid) {
        $node = $node_storage->load($nid);
        $row = current(array_filter($map_cache['node'] ?? [], fn($types) => isset($types['node']) && (int) $types['node']->entity_id === $nid));
        if ($node && $row && $row['node']->created_here && $nid !== $home) {
          $node->save();
        }
      }
    }
  }
}

// ========================================================== redirects ====
if (in_array('redirects', $steps, TRUE)) {
  $alias_manager = \Drupal::service('path_alias.manager');
  $sources = [];
  foreach ($bundle['nodes'] as $n) {
    foreach (array_filter(array_merge([$n['alias']], $n['other_aliases'])) as $alias) {
      $sources[trim($alias, '/')] = $n['nid'];
    }
  }
  foreach ($bundle['redirects'] as $r) {
    if ($r['enabled']) {
      $sources[trim($r['source'], '/')] ??= $r['nid'];
    }
  }
  foreach ($sources as $source => $d7_nid) {
    $target = $map_id('node', $d7_nid, 'node');
    if (!$target) {
      $count('redirect skipped: target not imported');
      continue;
    }
    $key = md5($source);
    if ($map_id('redirect', $key, 'redirect')) {
      $count('redirect kept');
      continue;
    }
    $new_alias = trim($alias_manager->getAliasByPath("/node/$target"), '/');
    if (mb_strtolower($new_alias) === mb_strtolower($source)) {
      $count('redirect not needed: same path');
      continue;
    }
    $alias_owner = $db->select('path_alias', 'p')->fields('p', ['path'])->condition('alias', "/$source")->condition('status', 1)->execute()->fetchField();
    $redirect_owner = $db->select('redirect', 'r')->fields('r', ['redirect_redirect__uri'])->condition('redirect_source__path', $source)->execute()->fetchField();
    if ($alias_owner || $redirect_owner) {
      $same = $alias_owner === "/node/$target" || $redirect_owner === "internal:/node/$target";
      $count($same ? 'redirect not needed: already resolves to the same node' : 'redirect SKIPPED: source already resolves on D10');
      if (!$same) {
        $note("redirect skipped: /$source already resolves to " . ($alias_owner ?: $redirect_owner) . " (wanted /node/$target)");
      }
      continue;
    }
    $count('redirect created');
    if ($apply) {
      $redirect = Redirect::create(['uid' => 1, 'language' => 'en', 'status_code' => 301]);
      $redirect->setSource($source);
      $redirect->setRedirect("node/$target");
      $redirect->save();
      $map_set('redirect', $key, 'redirect', (int) $redirect->id());
    }
  }
}

// =============================================================== urls ====
if (in_array('urls', $steps, TRUE)) {
  $alias_manager = \Drupal::service('path_alias.manager');
  $lines = [];
  foreach ($map_cache['node'] ?? [] as $d7_nid => $types) {
    if (isset($types['node'])) {
      $nid = (int) $types['node']->entity_id;
      $lines[] = $alias_manager->getAliasByPath("/node/$nid") . "\t" . ($types['node']->created_here ? 'created' : 'reused') . "\t" . ($d7[$d7_nid]['type'] ?? '') . "\t$d7_nid\t$nid";
    }
  }
  foreach ($map_cache['generated'] ?? [] as $id => $types) {
    if (isset($types['node'])) {
      $nid = (int) $types['node']->entity_id;
      $lines[] = $alias_manager->getAliasByPath("/node/$nid") . "\tcreated\tgenerated\t$id\t$nid";
    }
  }
  sort($lines);
  if ($apply) {
    file_put_contents("$bundle_dir/urls.txt", implode("\n", $lines) . "\n");
  }
  $stats['urls listed'] = count($lines);
}

// ============================================================= report ====
ksort($stats);
echo "\n";
foreach ($stats as $what => $n) {
  echo str_pad((string) $n, 6, ' ', STR_PAD_LEFT) . "  $what\n";
}
if ($notes) {
  echo "\nNotes (" . count($notes) . "):\n";
  foreach (array_slice($notes, 0, 80) as $line) {
    echo "  - $line\n";
  }
  if (count($notes) > 80) {
    echo '  ... ' . (count($notes) - 80) . " more\n";
  }
}
echo $apply ? "\nDone.\n" : "\nDry run only. Rerun with --apply to write.\n";
