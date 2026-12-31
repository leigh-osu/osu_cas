<?php

/**
 * @file
 * Renames uploaded images whose file name contains [ ] { } * or ?.
 *
 * ImageMagick 6 (Acquia) reads those characters as a wildcard pattern and
 * cannot open the file, so such an image has no image-style copies (blank
 * thumbnail, blank scaled image) and, when uploaded on Acquia, no stored
 * dimensions. osu_cas_multisite 1.43.2 renames new uploads; this repairs the
 * ones uploaded before it, using the same rule (photo[1].jpg becomes
 * photo-1.jpg, numbered if that name is taken).
 *
 * For each image it moves the file, updates the file record (uri and
 * filename), deletes image-style copies made under the old name, and fills in
 * width and height on any image field that references the file and has none
 * stored. Field values are written directly, so no entity gets a new revision
 * or a new changed date; the caches of the entities concerned are cleared.
 *
 * Left alone and reported: files missing on disk, and files that a text field
 * links to by address (renaming would break that link). SVG and non-image
 * files are not touched: ImageMagick never opens them.
 *
 * Dry run by default (reads only). Writes
 * rename_wildcard_image_files.<mode>.csv to scripts-dev/, or to the directory
 * named in ALIAS_LOG_DIR where scripts-dev is not deployed.
 *
 * Usage:
 *   drush scr scripts-dev/rename_wildcard_image_files.php
 *   drush scr scripts-dev/rename_wildcard_image_files.php -- --apply
 *   drush scr scripts-dev/rename_wildcard_image_files.php -- --apply --fid=94226
 */

use Drupal\Core\Cache\Cache;
use Drupal\Core\File\FileExists;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\osu_cas_multisite\EventSubscriber\UploadFilenameSubscriber;

$apply = in_array('--apply', $extra ?? [], TRUE);
$only = [];
foreach ($extra ?? [] as $arg) {
  if (preg_match('/^--fid=([\d,]+)$/', $arg, $m)) {
    $only = array_map('intval', explode(',', $m[1]));
  }
}
if (!class_exists(UploadFilenameSubscriber::class)) {
  print "osu_cas_multisite 1.43.2 or later is needed (UploadFilenameSubscriber).\n";
  return;
}

$db = \Drupal::database();
$fs = \Drupal::service('file_system');
$repository = \Drupal::service('file.repository');
$image_factory = \Drupal::service('image.factory');
$field_manager = \Drupal::service('entity_field.manager');
$entity_type_manager = \Drupal::entityTypeManager();

$files = [];
foreach ($db->query("SELECT fid, uri, filename, filemime, filesize FROM {file_managed} WHERE filemime LIKE 'image/%' AND filemime NOT LIKE '%svg%' ORDER BY fid") as $f) {
  $basename = substr($f->uri, strrpos($f->uri, '/') + 1);
  if (preg_match('/[\[\]{}*?]/', $basename) && (!$only || in_array((int) $f->fid, $only, TRUE))) {
    $files[(int) $f->fid] = $f;
  }
}

// Text fields that link to a file by its address, raw or URL-encoded.
$needles = [];
foreach ($files as $fid => $f) {
  $path = substr($f->uri, strpos($f->uri, '://') + 3);
  $needles['/' . $path] = $fid;
  $needles['/' . str_replace('%2F', '/', rawurlencode($path))] = $fid;
}
$linked = [];
if ($needles) {
  foreach (['text_long', 'text_with_summary', 'text', 'string_long', 'link'] as $field_type) {
    foreach ($field_manager->getFieldMapByFieldType($field_type) as $entity_type => $fields) {
      foreach (array_keys($fields) as $field_name) {
        foreach ([$entity_type . '__' . $field_name, $entity_type . '_revision__' . $field_name] as $table) {
          $column = $field_name . ($field_type === 'link' ? '_uri' : '_value');
          if (!$db->schema()->tableExists($table) || !$db->schema()->fieldExists($table, $column)) {
            continue;
          }
          foreach ($db->query("SELECT entity_id, $column AS txt FROM {" . $table . "} WHERE $column LIKE '%/files/%'") as $row) {
            foreach ($needles as $needle => $fid) {
              if (str_contains($row->txt, (string) $needle)) {
                $linked[$fid]["$table:$row->entity_id"] = TRUE;
              }
            }
          }
        }
      }
    }
  }
}

// Image fields, to fill in missing dimensions after the rename.
$image_fields = [];
foreach ($field_manager->getFieldMapByFieldType('image') as $entity_type => $fields) {
  foreach (array_keys($fields) as $field_name) {
    foreach ([$entity_type . '__' . $field_name, $entity_type . '_revision__' . $field_name] as $table) {
      if ($db->schema()->tableExists($table) && $db->schema()->fieldExists($table, $field_name . '_width')) {
        $image_fields[] = [$entity_type, $field_name, $table];
      }
    }
  }
}
// Media keeps its thumbnail in base tables.
foreach (['media_field_data', 'media_field_revision'] as $table) {
  if ($db->schema()->fieldExists($table, 'thumbnail__width')) {
    $image_fields[] = ['media', 'thumbnail_', $table];
  }
}

$styles = ImageStyle::loadMultiple();
$rows = [];
$tally = [];
$tags = [];
$reset = [];
foreach ($files as $fid => $f) {
  $directory = substr($f->uri, 0, strrpos($f->uri, '/'));
  $old_basename = substr($f->uri, strlen($directory) + 1);
  $target = $directory . '/' . UploadFilenameSubscriber::clean($old_basename);
  $usage = [];
  foreach ($db->query("SELECT module, type, id FROM {file_usage} WHERE fid = :fid", [':fid' => $fid]) as $use) {
    $usage[] = "$use->type:$use->id";
  }
  $dimensions = '';
  $filled = 0;
  if (!is_file($f->uri)) {
    $result = 'kept: missing on disk';
  }
  elseif (!empty($linked[$fid])) {
    $result = 'kept: linked from content';
  }
  elseif ($apply) {
    $file = File::load($fid);
    $moved = $repository->move($file, $target, FileExists::Rename);
    $target = $moved->getFileUri();
    // The stored name follows the file, unless an editor had given it another.
    if ($moved->getFilename() === $f->filename && $f->filename === $old_basename) {
      $moved->setFilename($fs->basename($target));
      $moved->save();
    }
    foreach ($styles as $style) {
      $style->flush($f->uri);
    }
    $image = $image_factory->get($target);
    if ($image->isValid()) {
      $dimensions = $image->getWidth() . 'x' . $image->getHeight();
      foreach ($image_fields as [$entity_type, $field_name, $table]) {
        $prefix = $field_name === 'thumbnail_' ? 'thumbnail__' : $field_name . '_';
        $id_column = $field_name === 'thumbnail_' ? 'mid' : 'entity_id';
        $query = $db->select($table, 't')->fields('t', [$id_column])
          ->condition($prefix . 'target_id', $fid)
          ->isNull($prefix . 'width');
        $ids = array_unique($query->execute()->fetchCol());
        if (!$ids) {
          continue;
        }
        $filled += $db->update($table)
          ->fields([$prefix . 'width' => $image->getWidth(), $prefix . 'height' => $image->getHeight()])
          ->condition($prefix . 'target_id', $fid)
          ->isNull($prefix . 'width')
          ->execute();
        foreach ($ids as $id) {
          $tags[] = "$entity_type:$id";
          $reset[$entity_type][$id] = $id;
        }
      }
      $result = 'renamed';
    }
    else {
      $result = 'renamed, still unreadable';
    }
  }
  else {
    $result = file_exists($target) ? 'would rename, numbered' : 'would rename';
  }
  $tally[$result] = ($tally[$result] ?? 0) + 1;
  $rows[] = [$fid, $result, $f->uri, $target, $f->filesize, $dimensions, $filled, implode(' ', $usage), implode(' ', array_keys($linked[$fid] ?? []))];
}

if ($apply) {
  foreach ($reset as $entity_type => $ids) {
    $entity_type_manager->getStorage($entity_type)->resetCache($ids);
  }
  if ($tags) {
    Cache::invalidateTags(array_unique($tags));
  }
}

$dir = getenv('ALIAS_LOG_DIR') ?: DRUPAL_ROOT . '/../scripts-dev';
$log = fopen($dir . '/rename_wildcard_image_files.' . ($apply ? 'applied' : 'dryrun') . '.csv', 'w');
fputcsv($log, ['fid', 'result', 'uri', 'target', 'bytes', 'dimensions', 'dimension_rows_filled', 'usage', 'linked_from']);
foreach ($rows as $row) {
  fputcsv($log, $row);
}
fclose($log);
print ($apply ? 'APPLIED' : 'DRY RUN (nothing written)') . ': ' . count($rows) . " image files with wildcard characters in the name\n";
foreach ($tally as $result => $count) {
  print "  $count $result\n";
}
