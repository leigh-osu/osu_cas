<?php

/**
 * @file
 * MMI groups: replace the D7 placeholder footer contact with the real one.
 *
 * D7 MMI group nodes were never given real contact details: they carry the
 * install defaults ("Paste your Google Map code in here.", Oregon State
 * University, Corvallis OR 97331, 541-737-1000, noreply@oregonstate.edu),
 * because the D7 theme printed the footer contact from a theme setting
 * instead. The D10 footer prints the group's fields, so every MMI page
 * showed the placeholder map text and a Corvallis address. Clear each field
 * only while it still holds its default; real values (the social links, or
 * anything an editor has entered since) are left alone.
 *
 * Then give every MMI group the contact details the D7 footer showed on
 * every page (D7 variable footer_message_msg): the institute's Hatfield
 * address, phone, email and information sheet. Only empty fields are filled.
 *
 * Usage: drush scr scripts-dev/mmi_group_footer_defaults.php [apply]
 */

$apply = in_array('apply', $extra ?? [], TRUE);
$ids = \Drupal::database()->query("SELECT destid1 FROM {migrate_map_mmi_node_og_group} WHERE destid1 IS NOT NULL")->fetchCol();
$defaults = [
  'field_group_map' => 'Paste your Google Map code in here.',
  'field_group_location_name' => 'Oregon State University',
  'field_group_location_city' => 'Corvallis',
  'field_group_location_state' => 'OR',
  'field_group_location_zip' => '97331',
  'field_group_phone' => '541-737-1000',
  'field_group_email' => 'noreply@oregonstate.edu',
];
// The address parts are only a default as a set: a group really in
// Corvallis keeps them once any part has been edited.
$address = ['field_group_location_name', 'field_group_location_city', 'field_group_location_state', 'field_group_location_zip'];

$plain = fn($group, $field) => $group->hasField($field) ? trim(html_entity_decode(strip_tags((string) $group->get($field)->value))) : NULL;

$groups = 0;
foreach (\Drupal::entityTypeManager()->getStorage('group')->loadMultiple($ids) as $group) {
  $address_is_default = TRUE;
  foreach ($address as $field) {
    $value = $plain($group, $field);
    if ($value !== NULL && $value !== '' && $value !== $defaults[$field]) {
      $address_is_default = FALSE;
    }
  }
  if ($group->hasField('field_group_location_address') && !$group->get('field_group_location_address')->isEmpty()) {
    $address_is_default = FALSE;
  }
  $cleared = [];
  foreach ($defaults as $field => $default) {
    if ($plain($group, $field) !== $default || (in_array($field, $address, TRUE) && !$address_is_default)) {
      continue;
    }
    $group->set($field, NULL);
    $cleared[] = substr($field, 12);
  }
  if ($cleared) {
    $groups++;
    print "group {$group->id()} ({$group->label()}): " . implode(', ', $cleared) . "\n";
    if ($apply) {
      $group->save();
    }
  }
}
print ($apply ? 'Cleared' : 'Would clear') . " placeholder contact details on $groups group(s)\n";

// ---- The D7 footer contact ---------------------------------------------
$contact = [
  'field_group_location_name' => 'Oregon State University Marine Mammal Institute',
  'field_group_location_address' => 'Hatfield Marine Science Center',
  'field_group_location_address2' => '2030 SE Marine Science Dr',
  'field_group_location_city' => 'Newport',
  'field_group_location_state' => 'OR',
  'field_group_location_zip' => '97365',
  'field_group_phone' => '541-867-0202',
  'field_group_email' => 'mmi_web@oregonstate.edu',
];
$address_fields = array_slice(array_keys($contact), 0, 6);

// The information sheet is an agsci file that was never a managed file;
// the footer wants a document media item.
$sheet_uri = 'public://main/about/dept_one-sheet_mmi.pdf';
$etm = \Drupal::entityTypeManager();
$sheet = NULL;
$files = $etm->getStorage('file')->loadByProperties(['uri' => $sheet_uri]);
$file = reset($files) ?: NULL;
if ($file) {
  $media = $etm->getStorage('media')->loadByProperties(['bundle' => 'document', 'field_media_file' => $file->id()]);
  $sheet = reset($media) ?: NULL;
}
$sheet_available = $sheet || file_exists($sheet_uri);
if (!$sheet && $sheet_available) {
  print 'information sheet: ' . ($apply ? 'creating' : 'would create') . " document media for $sheet_uri\n";
  if ($apply) {
    if (!$file) {
      $file = $etm->getStorage('file')->create(['uri' => $sheet_uri, 'uid' => 1, 'status' => 1]);
      $file->save();
    }
    $sheet = $etm->getStorage('media')->create([
      'bundle' => 'document',
      'name' => 'Marine Mammal Institute information sheet',
      'uid' => 1,
      'status' => 1,
      'field_media_file' => ['target_id' => $file->id()],
    ]);
    foreach (['field_domain_access', 'field_domain_source'] as $field) {
      if ($sheet->hasField($field)) {
        $sheet->set($field, 'mmi_oregonstate_edu');
      }
    }
    $sheet->save();
  }
}
elseif (!$sheet_available) {
  print "information sheet: $sheet_uri is not on disk; link not added\n";
}

$filled_groups = 0;
foreach ($etm->getStorage('group')->loadMultiple($ids) as $group) {
  $filled = [];
  // The address is one unit: fill it only when the group has none at all.
  $has_address = FALSE;
  foreach ($address_fields as $field) {
    if ($group->hasField($field) && !$group->get($field)->isEmpty()) {
      $has_address = TRUE;
    }
  }
  foreach ($contact as $field => $value) {
    if (!$group->hasField($field) || !$group->get($field)->isEmpty() || (in_array($field, $address_fields, TRUE) && $has_address)) {
      continue;
    }
    $group->set($field, $value);
    $filled[] = substr($field, 12);
  }
  if ($sheet_available && $group->hasField('field_group_info_sheet') && $group->get('field_group_info_sheet')->isEmpty()) {
    if ($sheet) {
      $group->set('field_group_info_sheet', $sheet->id());
    }
    $filled[] = 'info_sheet';
  }
  if ($filled) {
    $filled_groups++;
    print "group {$group->id()} ({$group->label()}): + " . implode(', ', $filled) . "\n";
    if ($apply) {
      $group->save();
    }
  }
}
print ($apply ? 'Filled' : 'Would fill') . " MMI contact details on $filled_groups group(s)\n";
