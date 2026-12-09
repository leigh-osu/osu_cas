#!/usr/bin/env bash
#
# varietytrials_migrate.sh [all|import|rollback|status]
#
# Builds Organic Variety Trial Reports (D7 eorg-variety7, database
# eorg_variety -> D10 varietytrials.eorganic.info) on the local site.
#
# "all" is the whole build on a freshly installed site (minimal profile), in
# order: modules, content model, migrations, displays, post-migration
# fix-ups, search index. Every step is idempotent.
#
# Only published content and active accounts migrate. Not carried over: the
# 106 blocked accounts, the three report_import (Feeds) nodes, and the 158
# D7 file rows that no trial report references.
#
# Refresh the D7 source first, in the agscid7 project:
#   localscripts/sync_d7_backup.sh --site varietytrials
#
set -uo pipefail
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
cd "$(dirname "$SELF")/.."
URI="${URI:-https://ddev.varietytrials.eorganic.info}"
drush() { ddev drush --uri="$URI" "$@"; }
quiet() { grep -v -i deprecat | grep -v "^$"; }

MODULES=(
  admin_toolbar admin_toolbar_tools automated_cron better_exposed_filters
  block ckeditor5 config contextual dblog dynamic_page_cache editor field_ui
  file filter help menu_link_content menu_ui module_filter node options
  page_cache path phpass search shield syslog taxonomy text toolbar update
  views views_ui
  osu_varietytrials osu_varietytrials_migrate
)
MIGRATIONS=(
  varietytrials_user
  varietytrials_file
  varietytrials_term
  varietytrials_node_trial_report
)

case "${1:-import}" in
  all)
    drush pm:install -y "${MODULES[@]}" 2>&1 | quiet | tail -3
    drush cache:rebuild 2>&1 | quiet
    drush php:script scripts-dev/varietytrials_build_content_model.php 2>&1 | quiet
    "$SELF" import
    drush php:script scripts-dev/varietytrials_build_display.php 2>&1 | quiet
    drush php:script scripts-dev/varietytrials_post_migrate.php 2>&1 | quiet
    drush cache:rebuild 2>&1 | quiet
    # Core search indexes 100 nodes per cron run.
    drush cron 2>&1 | quiet; drush cron 2>&1 | quiet
    ;;
  import)
    for m in "${MIGRATIONS[@]}"; do
      drush migrate:import "$m" 2>&1 | grep -E "Processed|\[error\]" | sed "s/^.*\[notice\] //"
    done
    drush migrate:status --tag=varietytrials 2>&1 | grep -E "varietytrials_|Migration ID"
    ;;
  rollback)
    drush migrate:rollback --tag=varietytrials 2>&1 | grep -E "Rolled back|\[error\]" | sed "s/^.*\[notice\] //"
    ;;
  status)
    drush migrate:status --tag=varietytrials 2>&1 | grep -E "varietytrials_|Migration ID"
    ;;
  *)
    echo "usage: $0 [all|import|rollback|status]" >&2; exit 1 ;;
esac
