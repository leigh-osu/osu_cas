<?php

/**
 * @file
 * Build the Specialty Carrots content model.
 *
 * One-shot, idempotent. Mirrors the D7 eorg-carrots7 model (machine names,
 * labels, cardinality, allowed values, help text) for what holds data in D7:
 * the carrot and page types, and the two image styles the carrots use.
 * Not built, deliberately:
 *   - the article type (no nodes) and the empty "tags" vocabulary;
 *   - comments: closed on every type on D7, and there are none.
 *
 * Run with:
 *   ddev drush --uri=https://ddev.carrots.eorganic.info \
 *     php:script scripts-dev/carrots_build_content_model.php
 * then `cex` the result.
 */

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\image\Entity\ImageStyle;
use Drupal\node\Entity\NodeType;
use Drupal\pathauto\Entity\PathautoPattern;

// -- Text format. -----------------------------------------------------------
// The two page bodies are filtered_html on D7.
if (!FilterFormat::load('filtered_html')) {
  FilterFormat::create([
    'format' => 'filtered_html',
    'name' => 'Filtered HTML',
    'weight' => 0,
    'filters' => [
      'filter_url' => ['status' => TRUE, 'weight' => 0, 'settings' => ['filter_url_length' => 72]],
      'filter_html' => ['status' => TRUE, 'weight' => 1, 'settings' => [
        'allowed_html' => '<a href hreflang> <em> <strong> <cite> <blockquote cite> <code> <ul type> <ol start type> <li> <dl> <dt> <dd> <br> <p>',
        'filter_html_help' => TRUE,
        'filter_html_nofollow' => FALSE,
      ]],
      'filter_autop' => ['status' => TRUE, 'weight' => 2],
      'filter_htmlcorrector' => ['status' => TRUE, 'weight' => 10],
    ],
  ])->save();
  print "format filtered_html\n";
}

// -- Image styles (D7 jumbo-580w and tile-250w). ----------------------------
$styles = [
  'jumbo_580w' => ['Jumbo (580 wide)', 'image_scale', ['width' => 580, 'height' => NULL, 'upscale' => FALSE]],
  'tile_250w' => ['Tile (250 x 360)', 'image_scale_and_crop', ['width' => 250, 'height' => 360, 'anchor' => 'center-center']],
];
foreach ($styles as $name => [$label, $effect, $data]) {
  if (!ImageStyle::load($name)) {
    $style = ImageStyle::create(['name' => $name, 'label' => $label]);
    $style->addImageEffect(['id' => $effect, 'weight' => 0, 'data' => $data]);
    $style->save();
    print "image style $name\n";
  }
}

// -- Content types. ---------------------------------------------------------
// D7 node options: carrots keep revisions, pages do not; neither shows the
// author/date line.
$types = [
  'page' => ['Basic page', "Use <em>basic pages</em> for your static content, such as an 'About us' page.", FALSE],
  'carrot' => ['Carrot', 'A carrot variety or advanced selection in the gallery: its photograph and its traits.', TRUE],
];
foreach ($types as $type => [$label, $description, $new_revision]) {
  if (!NodeType::load($type)) {
    $node_type = NodeType::create(['type' => $type, 'name' => $label, 'description' => $description, 'display_submitted' => FALSE, 'new_revision' => $new_revision]);
    $node_type->save();
    node_add_body_field($node_type);
    print "type $type\n";
  }
}

// -- Carrot fields. ---------------------------------------------------------
$list = fn(array $values) => ['allowed_values' => $values];
$image_storage = ['target_type' => 'file', 'uri_scheme' => 'public', 'display_field' => FALSE, 'display_default' => FALSE, 'default_image' => ['uuid' => NULL, 'alt' => '', 'title' => '', 'width' => NULL, 'height' => NULL]];
// D7 leaves the alternative text optional (six photographs have none).
$image = ['file_directory' => '', 'file_extensions' => 'png gif jpg jpeg', 'max_filesize' => '', 'max_resolution' => '', 'min_resolution' => '', 'alt_field' => TRUE, 'alt_field_required' => FALSE, 'title_field' => FALSE, 'title_field_required' => FALSE, 'default_image' => ['uuid' => NULL, 'alt' => '', 'title' => '', 'width' => NULL, 'height' => NULL], 'handler' => 'default:file', 'handler_settings' => []];

// name => [type, cardinality, storage settings, label, required, description, field settings].
$fields = [
  'field_carrot_primary_image' => ['image', 1, $image_storage, 'Primary Image', FALSE, 'This image will be the largest on the carrot page and used on the carrot list page', $image],
  'field_carrot_additional_images' => ['image', -1, $image_storage, 'Additional images', FALSE, '', $image],
  'field_carrot_color' => ['list_string', -1, $list(['orange' => 'Orange', 'orangered' => 'Orange Red', 'yellow' => 'Yellow', 'paleyellow' => 'Pale Yellow', 'red' => 'Red', 'po' => 'Purple Orange', 'py' => 'Purple Yellow', 'pyp' => 'Purple Yellow Purple']), 'Color', FALSE, 'You can choose multiples', []],
  'field_carrot_shape' => ['list_string', 1, $list(['conical' => 'Conical', 'cylindrical' => 'Cylindrical', 'thincylindrical' => 'Thin Cylindrical', 'thinconical' => 'Thin Conical']), 'Shape', FALSE, '', []],
  'field_carrot_length' => ['list_string', 1, $list(['short' => 'Short', 'medium' => 'Medium', 'mediumlong' => 'Medium Long', 'long' => 'Long']), 'Length', FALSE, '', []],
  'field_carrot_resistance' => ['list_string', 1, $list(['nematode' => 'Nematode Resistance']), 'Disease Resistance', FALSE, '', []],
  'field_carrot_top_size' => ['list_string', 1, $list(['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large']), 'Top Size', FALSE, '', []],
  'field_carrot_flavor' => ['list_string', 1, $list(['belowaverage' => 'Below Average', 'average' => 'Average', 'verygood' => 'Very Good']), 'Flavor', FALSE, '', []],
  'field_carrot_origin' => ['list_string', 1, $list(['asia' => 'Asia', 'australia' => 'Australia', 'brazil' => 'Brazil', 'brazileurope' => 'Brazil/Europe', 'china' => 'China', 'europe' => 'Europe', 'turkey' => 'Turkey']), 'Origin', FALSE, '', []],
  'field_carrot_available' => ['list_integer', 1, $list([0 => 'No', 1 => 'Yes']), 'Commercially available', TRUE, '', []],
  'field_carrot_commercial_name' => ['string', 1, ['max_length' => 255], 'Commercial name', FALSE, '', []],
];
foreach ($fields as $name => [$type, $cardinality, $storage_settings, $label, $required, $description, $settings]) {
  if (!FieldStorageConfig::loadByName('node', $name)) {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'cardinality' => $cardinality, 'settings' => $storage_settings])->save();
    print "storage $name\n";
  }
  if (!FieldConfig::loadByName('node', 'carrot', $name)) {
    FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'carrot', 'label' => $label, 'required' => $required, 'description' => $description, 'settings' => $settings])->save();
    print "field $name\n";
  }
}

// -- Edit forms (D7 widgets and order). -------------------------------------
$body = ['type' => 'text_textarea_with_summary', 'settings' => ['rows' => 20, 'summary_rows' => 5]];
$picture = ['type' => 'image_image', 'settings' => ['progress_indicator' => 'throbber', 'preview_image_style' => 'thumbnail']];
$buttons = ['type' => 'options_buttons'];
$forms = [
  'page' => ['title' => ['type' => 'string_textfield'], 'body' => $body, 'path' => ['type' => 'path']],
  'carrot' => [
    'title' => ['type' => 'string_textfield'],
    'body' => $body,
    'field_carrot_primary_image' => $picture,
    'field_carrot_additional_images' => $picture,
    'path' => ['type' => 'path'],
    'field_carrot_color' => $buttons,
    'field_carrot_shape' => $buttons,
    'field_carrot_length' => $buttons,
    'field_carrot_resistance' => $buttons,
    'field_carrot_top_size' => $buttons,
    'field_carrot_flavor' => $buttons,
    'field_carrot_origin' => $buttons,
    'field_carrot_available' => $buttons,
    // Shown only when "Commercially available" is Yes (osu_carrots).
    'field_carrot_commercial_name' => ['type' => 'string_textfield', 'settings' => ['size' => 60]],
  ],
];
foreach ($forms as $bundle => $widgets) {
  $form = EntityFormDisplay::load("node.$bundle.default") ?? EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => $bundle, 'mode' => 'default', 'status' => TRUE]);
  $weight = 0;
  foreach ($widgets as $name => $widget) {
    $form->setComponent($name, $widget + ['weight' => $weight++]);
  }
  foreach (['promote', 'sticky'] as $hidden) {
    $form->removeComponent($hidden);
  }
  $form->save();
  print "form display $bundle\n";
}

// -- URL aliases (D7 pathauto: content/[node:title]). -----------------------
if (!PathautoPattern::load('content')) {
  PathautoPattern::create(['id' => 'content', 'label' => 'Content', 'type' => 'canonical_entities:node', 'pattern' => 'content/[node:title]', 'weight' => 0])->save();
  print "pathauto pattern\n";
}
print "done\n";
