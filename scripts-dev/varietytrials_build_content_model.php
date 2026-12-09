<?php

/**
 * @file
 * Build the Organic Variety Trial Reports content model.
 *
 * One-shot, idempotent. Mirrors the D7 eorg-variety7 model (machine names,
 * labels, cardinality, allowed values, help text) for what holds data in D7:
 * the trial_report type and the three vocabularies it references.
 * Not built, deliberately:
 *   - page and article types (no nodes) and the empty "tags" vocabulary;
 *   - report_import (three Feeds importer nodes from the 2013 load);
 *   - comments: D7 used Disqus on trial reports and has no native comments.
 *
 * Run with:
 *   ddev drush --uri=https://ddev.varietytrials.eorganic.info \
 *     php:script scripts-dev/varietytrials_build_content_model.php
 * then `cex` the result.
 */

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;

// -- Text formats. ----------------------------------------------------------
// Report descriptions are plain_text (144) or filtered_html (6) on D7.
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

// -- Vocabularies (D7 machine names and labels, verbatim). -----------------
foreach (['variety_trial_tags' => 'Variety Trial Tags', 'project' => 'Project', 'institution' => 'Institution'] as $vid => $label) {
  if (!Vocabulary::load($vid)) {
    Vocabulary::create(['vid' => $vid, 'name' => $label])->save();
    print "vocab $vid\n";
  }
}

// -- Content type. ----------------------------------------------------------
if (!NodeType::load('trial_report')) {
  NodeType::create([
    'type' => 'trial_report',
    'name' => 'Variety Trial Report',
    'description' => 'A report on an organic crop variety trial: where and when it ran, the crops, and the report PDF.',
    'display_submitted' => FALSE,
    'new_revision' => TRUE,
  ])->save();
  print "type trial_report\n";
}

// -- Fields. ----------------------------------------------------------------
// D7 allowed values for Location, in D7 order (states and territories).
$states = ['AL', 'AK', 'AS', 'AZ', 'AR', 'CA', 'CZ', 'CO', 'CT', 'DE', 'FM', 'FL', 'GA', 'GU', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MH', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'MP', 'OH', 'OK', 'OR', 'PW', 'PA', 'PR', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VI', 'VA', 'WA', 'WV', 'WI', 'WY'];
$term = fn(string $vid, bool $auto_create) => ['handler' => 'default:taxonomy_term', 'handler_settings' => ['target_bundles' => [$vid => $vid], 'auto_create' => $auto_create]];

// name => [type, cardinality, storage settings, label, required, description, field settings].
$fields = [
  'field_description' => ['text_long', 1, [], 'Description', FALSE, '', []],
  'field_tags' => ['entity_reference', -1, ['target_type' => 'taxonomy_term'], 'Tags', TRUE, 'Type in the crop this report is about. This is an auto-complete field, please pick an existing tag if it is a close match. Use commas to separate multiple entries.', $term('variety_trial_tags', TRUE)],
  'field_location' => ['list_string', -1, ['allowed_values' => array_combine($states, $states)], 'Location', TRUE, '', []],
  'field_publication_date' => ['integer', 1, [], 'Publication date', FALSE, 'Year only format please, e.g. <em>2013</em>', ['min' => 1800, 'max' => 2100]],
  'field_report' => ['file', -1, ['display_field' => TRUE, 'display_default' => TRUE, 'uri_scheme' => 'public', 'target_type' => 'file'], 'Report', TRUE, '', ['file_directory' => '', 'file_extensions' => 'pdf', 'max_filesize' => '100 MB', 'description_field' => TRUE, 'handler' => 'default:file', 'handler_settings' => []]],
  'field_project' => ['entity_reference', -1, ['target_type' => 'taxonomy_term'], 'Project', FALSE, '', $term('project', FALSE)],
  'field_institution' => ['entity_reference', 1, ['target_type' => 'taxonomy_term'], 'Institution', FALSE, 'Start typing to see if the institution already exists in the system, if not you can add it here.', $term('institution', TRUE)],
];
foreach ($fields as $name => [$type, $cardinality, $storage_settings, $label, $required, $description, $settings]) {
  if (!FieldStorageConfig::loadByName('node', $name)) {
    FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'cardinality' => $cardinality, 'settings' => $storage_settings])->save();
    print "storage $name\n";
  }
  if (!FieldConfig::loadByName('node', 'trial_report', $name)) {
    FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'trial_report', 'label' => $label, 'required' => $required, 'description' => $description, 'settings' => $settings])->save();
    print "field $name\n";
  }
}

// -- Edit form (D7 widgets and order). --------------------------------------
$form = EntityFormDisplay::load('node.trial_report.default') ?? EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'trial_report', 'mode' => 'default', 'status' => TRUE]);
$widgets = [
  'title' => ['type' => 'string_textfield'],
  'field_description' => ['type' => 'text_textarea', 'settings' => ['rows' => 5]],
  'field_tags' => ['type' => 'entity_reference_autocomplete_tags'],
  'field_location' => ['type' => 'options_select'],
  'field_publication_date' => ['type' => 'number'],
  'field_report' => ['type' => 'file_generic'],
  'field_project' => ['type' => 'options_select'],
  'field_institution' => ['type' => 'entity_reference_autocomplete'],
];
$weight = 0;
foreach ($widgets as $name => $widget) {
  $form->setComponent($name, $widget + ['weight' => $weight++]);
}
foreach (['promote', 'sticky'] as $hidden) {
  $form->removeComponent($hidden);
}
$form->save();
print "form display\ndone\n";
