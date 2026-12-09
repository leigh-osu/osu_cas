#!/usr/bin/env bash
#
# beanipm_migrate.sh [all|import|rollback|status]
#
# Builds Bean IPM (D7 pbg-beanipm7, database pbg_beanipm -> D10
# beanipm.pbgworks.org) on the local site.
#
# "all" is the whole build on a freshly installed site (minimal profile), in
# order: modules, content model, migrations, displays, post-migration
# fix-ups and checks. Every step is idempotent.
#
# Only active accounts migrate (all 45 pages are published). Not carried
# over: the two blocked accounts, the four users/<name> aliases, and the 59
# D7 file rows that no image item shows.
#
# Refresh the D7 source first, in the agscid7 project:
#   localscripts/sync_d7_backup.sh --site beanipm
#
set -uo pipefail
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
cd "$(dirname "$SELF")/.."
URI="${URI:-https://ddev.beanipm.pbgworks.org}"
drush() { ddev drush --uri="$URI" "$@"; }
quiet() { grep -v -i deprecat | grep -v "^$"; }

MODULES=(
  admin_toolbar admin_toolbar_tools automated_cron block ckeditor5 config
  contextual dblog dynamic_page_cache editor entity_reference_revisions
  field_ui file filter help image link menu_link_content menu_ui
  module_filter node options page_cache paragraphs path pathauto phpass
  shield syslog taxonomy text token toolbar update views views_ui
  osu_beanipm osu_beanipm_migrate
)
MIGRATIONS=(
  beanipm_user
  beanipm_file
  beanipm_term
  beanipm_paragraph_image
  beanipm_node_page
  beanipm_url_alias
)

case "${1:-import}" in
  all)
    drush pm:install -y "${MODULES[@]}" 2>&1 | quiet | tail -3
    drush cache:rebuild 2>&1 | quiet
    drush php:script scripts-dev/beanipm_build_content_model.php 2>&1 | quiet
    "$SELF" import
    drush php:script scripts-dev/beanipm_build_display.php 2>&1 | quiet
    drush php:script scripts-dev/beanipm_post_migrate.php 2>&1 | quiet
    drush cache:rebuild 2>&1 | quiet
    ;;
  import)
    for m in "${MIGRATIONS[@]}"; do
      drush migrate:import "$m" 2>&1 | grep -E "Processed|\[error\]" | sed "s/^.*\[notice\] //"
    done
    drush migrate:status --tag=beanipm 2>&1 | grep -E "beanipm_|Migration ID"
    ;;
  rollback)
    drush migrate:rollback --tag=beanipm 2>&1 | grep -E "Rolled back|\[error\]" | sed "s/^.*\[notice\] //"
    ;;
  status)
    drush migrate:status --tag=beanipm 2>&1 | grep -E "beanipm_|Migration ID"
    ;;
  *)
    echo "usage: $0 [all|import|rollback|status]" >&2; exit 1 ;;
esac
