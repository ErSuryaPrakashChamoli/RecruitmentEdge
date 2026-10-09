#!/usr/bin/env bash
#
# Client #1 Stage B — read-only data-preservation check (docs/runbooks/client-1-stage-b-rehearsal.md).
#
# Compares two databases on ONE isolated rehearsal server:
#   BEFORE  the untouched restore of the backup (never migrated)
#   AFTER   the restore that was migrated
# For every BEFORE table it prints: rows before, rows after, BEFORE rows with no exact (null-safe)
# match in AFTER on every BEFORE column still present, and BEFORE columns dropped in AFTER.
# Method proven in Stage A (docs/client-1-migration-repair-report.md §21.5).
#
# Read-only: it issues SELECT statements only. It never writes, never connects anywhere but the
# server named below, and contains no credentials.
#
# Usage:
#   export REHEARSAL_DB_HOST=<rehearsal host> REHEARSAL_DB_USER=<read-only user>
#   export EXPECT_SERVER_HOSTNAME=<value of SELECT @@hostname on the rehearsal server>
#   export MYSQL_PWD=<password>          # or use a ~/.my.cnf readable only by you
#   docs/runbooks/client-1-preservation-check.sh compare <before_db> <after_db> > preservation.txt
#   docs/runbooks/client-1-preservation-check.sh counts  <db>                  > counts.txt
#   docs/runbooks/client-1-preservation-check.sh schema  <db> | sha256sum     # compare with the runbook's reference
#   docs/runbooks/client-1-preservation-check.sh migrations <db>              # count and fingerprint of applied migrations
#
# Exit codes: 0 no original row lost or altered · 2 refused (identity/arguments) · 3 rows lost or altered.

set -euo pipefail

: "${REHEARSAL_DB_HOST:?set REHEARSAL_DB_HOST to the isolated rehearsal server}"
: "${REHEARSAL_DB_USER:?set REHEARSAL_DB_USER to a read-only rehearsal account}"
: "${EXPECT_SERVER_HOSTNAME:?set EXPECT_SERVER_HOSTNAME to the rehearsal server s @@hostname}"

q() { mysql -h"$REHEARSAL_DB_HOST" -u"$REHEARSAL_DB_USER" -N --batch -e "$1"; }

actual=$(q "SELECT @@hostname")
if [ "$actual" != "$EXPECT_SERVER_HOSTNAME" ]; then
  echo "refused: server reports @@hostname '$actual', expected '$EXPECT_SERVER_HOSTNAME'" >&2
  exit 2
fi

exists() { [ "$(q "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='$1'")" = "1" ]; }

# schema and migrations print only the fingerprinted content (no header), so their output can be
# piped to sha256sum and compared with the reference values in the runbook.
case "${1:-}" in
  schema)
    # Canonical schema from information_schema: tables, columns (type, nullability, default, charset,
    # collation, extra), indexes, foreign keys with their rules, and triggers. Independent of how
    # SHOW CREATE TABLE renders a table (a dump restore prints explicit CHARACTER SET clauses).
    db="${2:?database}"; exists "$db" || { echo "refused: no database $db" >&2; exit 2; }
    q "SELECT 'T', table_name, engine, table_collation FROM information_schema.tables WHERE table_schema='$db' ORDER BY table_name"
    q "SELECT 'C', table_name, ordinal_position, column_name, column_type, is_nullable, IFNULL(column_default,'<NULL>'), IFNULL(character_set_name,''), IFNULL(collation_name,''), extra FROM information_schema.columns WHERE table_schema='$db' ORDER BY table_name, ordinal_position"
    q "SELECT 'I', table_name, index_name, non_unique, seq_in_index, column_name, IFNULL(sub_part,''), index_type FROM information_schema.statistics WHERE table_schema='$db' ORDER BY table_name, index_name, seq_in_index"
    q "SELECT 'F', k.table_name, k.constraint_name, k.ordinal_position, k.column_name, k.referenced_table_name, k.referenced_column_name, r.update_rule, r.delete_rule FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r ON r.constraint_schema=k.constraint_schema AND r.constraint_name=k.constraint_name AND r.table_name=k.table_name WHERE k.table_schema='$db' AND k.referenced_table_name IS NOT NULL ORDER BY k.table_name, k.constraint_name, k.ordinal_position"
    q "SELECT 'G', event_object_table, trigger_name, action_timing, event_manipulation FROM information_schema.triggers WHERE trigger_schema='$db' ORDER BY event_object_table, trigger_name"
    exit 0
    ;;
  migrations)
    db="${2:?database}"; exists "$db" || { echo "refused: no database $db" >&2; exit 2; }
    echo "migrations=$(q "SELECT COUNT(*) FROM \`$db\`.migrations") last=$(q "SELECT migration FROM \`$db\`.migrations ORDER BY id DESC LIMIT 1")"
    echo "names_sha256=$(q "SELECT migration FROM \`$db\`.migrations ORDER BY id" | sha256sum | cut -d' ' -f1)"
    exit 0
    ;;
esac

echo "# server @@hostname=$actual version=$(q "SELECT @@version") session_tz=$(q "SELECT @@session.time_zone") at=$(date -u +%FT%TZ)"

case "${1:-}" in
  counts)
    db="${2:?database}"; exists "$db" || { echo "refused: no database $db" >&2; exit 2; }
    printf "%-40s %10s\n" table rows
    for t in $(q "SELECT table_name FROM information_schema.tables WHERE table_schema='$db' AND table_type='BASE TABLE' ORDER BY table_name"); do
      printf "%-40s %10s\n" "$t" "$(q "SELECT COUNT(*) FROM \`$db\`.\`$t\`")"
    done
    ;;
  compare)
    B="${2:?before database}"; A="${3:?after database}"
    [ "$B" != "$A" ] || { echo "refused: BEFORE and AFTER are the same database" >&2; exit 2; }
    exists "$B" && exists "$A" || { echo "refused: both databases must exist on this server" >&2; exit 2; }
    lost=0
    printf "%-40s %8s %8s %8s  %s\n" table before after missing dropped_columns
    for t in $(q "SELECT table_name FROM information_schema.tables WHERE table_schema='$B' AND table_type='BASE TABLE' ORDER BY table_name"); do
      nb=$(q "SELECT COUNT(*) FROM \`$B\`.\`$t\`")
      if [ "$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$A' AND table_name='$t'")" = "0" ]; then
        printf "%-40s %8s %8s %8s  %s\n" "$t" "$nb" "-" "TABLE-GONE" ""; lost=1; continue
      fi
      cols=$(q "SELECT GROUP_CONCAT(c.column_name ORDER BY c.ordinal_position) FROM information_schema.columns c JOIN information_schema.columns a ON a.table_schema='$A' AND a.table_name=c.table_name AND a.column_name=c.column_name WHERE c.table_schema='$B' AND c.table_name='$t'")
      dropped=$(q "SELECT IFNULL(GROUP_CONCAT(c.column_name),'') FROM information_schema.columns c LEFT JOIN information_schema.columns a ON a.table_schema='$A' AND a.table_name=c.table_name AND a.column_name=c.column_name WHERE c.table_schema='$B' AND c.table_name='$t' AND a.column_name IS NULL")
      na=$(q "SELECT COUNT(*) FROM \`$A\`.\`$t\`")
      cond=$(echo "$cols" | tr ',' '\n' | sed "s/.*/x.\`&\` <=> y.\`&\`/" | paste -sd' ' | sed 's/ x\./ AND x./g')
      missing=$(q "SELECT COUNT(*) FROM \`$B\`.\`$t\` x WHERE NOT EXISTS (SELECT 1 FROM \`$A\`.\`$t\` y WHERE $cond)")
      [ "$missing" = "0" ] || lost=1
      printf "%-40s %8s %8s %8s  %s\n" "$t" "$nb" "$na" "$missing" "$dropped"
    done
    [ "$lost" = "0" ] && echo "# RESULT: no original row lost or altered" || { echo "# RESULT: ORIGINAL ROWS LOST OR ALTERED — stop (runbook §8)"; exit 3; }
    ;;
  *)
    echo "usage: $0 compare <before_db> <after_db> | counts <db> | schema <db> | migrations <db>" >&2; exit 2
    ;;
esac
