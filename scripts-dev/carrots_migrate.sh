#!/usr/bin/env bash
#
# carrots_migrate.sh [all|import|rollback|status]
#
# Builds Specialty Carrots (D7 eorg-carrots7, database eorg_carrots -> D10
# carrots.eorganic.info) on the local site.
#
# "all" is the whole build on a freshly installed site (minimal profile), in
# order: modules, content model, migrations, displays, post-migration
# fix-ups. Every step is idempotent.
#
# Only published content and active accounts migrate (D7 has nothing
# unpublished or blocked). Not carried over: the six D7 file rows no carrot
# shows (five replaced uploads, the Feeds import CSV), node revision history,
# and the users/... aliases.
#
# Refresh the D7 source first, in the agscid7 project:
#   localscripts/sync_d7_backup.sh --site carrots
#
set -uo pipefail
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
cd "$(dirname "$SELF")/.."
URI="${URI:-https://ddev.carrots.eorganic.info}"
drush() { ddev drush --uri="$URI" "$@"; }
quiet() { grep -v -i deprecat | grep -v "^$"; }

MODULES=(
  admin_toolbar admin_toolbar_tools automated_cron better_exposed_filters
  block ckeditor5 config contextual dblog dynamic_page_cache editor field_ui
  file filter help image menu_link_content menu_ui module_filter node options
  page_cache path pathauto phpass shield syslog text token toolbar update
  views views_data_export views_ui
  osu_carrots osu_carrots_migrate
)
MIGRATIONS=(
  carrots_user
  carrots_file
  carrots_node_page
  carrots_node_carrot
  carrots_url_alias
)

case "${1:-import}" in
  all)
    drush pm:install -y "${MODULES[@]}" 2>&1 | quiet | tail -3
    drush cache:rebuild 2>&1 | quiet
    drush php:script scripts-dev/carrots_build_content_model.php 2>&1 | quiet
    "$SELF" import
    drush php:script scripts-dev/carrots_build_display.php 2>&1 | quiet
    drush php:script scripts-dev/carrots_post_migrate.php 2>&1 | quiet
    drush cache:rebuild 2>&1 | quiet
    ;;
  import)
    for m in "${MIGRATIONS[@]}"; do
      drush migrate:import "$m" 2>&1 | grep -E "Processed|\[error\]" | sed "s/^.*\[notice\] //"
    done
    drush migrate:status --tag=carrots 2>&1 | grep -E "carrots_|Migration ID"
    ;;
  rollback)
    drush migrate:rollback --tag=carrots 2>&1 | grep -E "Rolled back|\[error\]" | sed "s/^.*\[notice\] //"
    ;;
  status)
    drush migrate:status --tag=carrots 2>&1 | grep -E "carrots_|Migration ID"
    ;;
  *)
    echo "usage: $0 [all|import|rollback|status]" >&2; exit 1 ;;
esac
