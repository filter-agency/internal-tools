#!/usr/bin/env bash
# Copy the droplet's internal_tools database into an AWS RDS database, then compare row counts per table.
# The RDS databases are private, so the restore runs inside the environment's web container (ECS Exec),
# which fetches the dump from S3 through a short-lived link.
#
# Rehearsal (scratch database on the staging RDS; the staging app is untouched):
#   deploy/aws/migrate-data.sh staging internal_tools_rehearsal
# Cutover (droplet already in maintenance mode with its workers and cron stopped):
#   deploy/aws/migrate-data.sh production --replace-production
#
# Needs: AWS_PROFILE for the Internal Tools account, root SSH to the droplet, session-manager-plugin.
set -euo pipefail

usage="usage: $0 staging <scratch-database> | $0 production --replace-production"
ENV_NAME=${1:?$usage}
ARG=${2:?$usage}
case "$ENV_NAME" in
  staging) TARGET_DB=$ARG; MODE=scratch ;;
  production) [ "$ARG" = "--replace-production" ] || { echo "$usage" >&2; exit 1; }; TARGET_DB=; MODE=replace ;;
  *) echo "$usage" >&2; exit 1 ;;
esac
if [ -n "$TARGET_DB" ] && ! [[ "$TARGET_DB" =~ ^[a-z0-9_]+$ ]]; then echo "Bad database name" >&2; exit 1; fi

export AWS_REGION=${AWS_REGION:-eu-west-2}
DROPLET=${DROPLET:-root@159.65.19.139}
SOURCE_DB=internal_tools
BUCKET=internal-tools-legacy-backups-$(aws sts get-caller-identity --query Account --output text)
CLUSTER=internal-tools-$ENV_NAME
KEY=cutover/$SOURCE_DB-$(date -u +%Y%m%dT%H%M%SZ).sql.gz

WORK=$(mktemp -d)
cleanup() {
  rm -rf "$WORK"
  aws s3 rm "s3://$BUCKET/$KEY" --only-show-errors 2>/dev/null || true
}
trap cleanup EXIT
SECONDS=0

echo "1/4 Dumping $SOURCE_DB on the droplet..."
ssh -o BatchMode=yes "$DROPLET" "mysqldump --single-transaction --quick --no-tablespaces $SOURCE_DB | gzip" > "$WORK/dump.sql.gz"
gzip -t "$WORK/dump.sql.gz"
gunzip -c "$WORK/dump.sql.gz" | tail -1 | grep -q "Dump completed" || { echo "Dump is incomplete" >&2; exit 1; }
ssh -o BatchMode=yes "$DROPLET" bash -s -- "$SOURCE_DB" > "$WORK/source-counts" <<'SH'
mysql -N "$1" -e "show full tables where Table_type = 'BASE TABLE'" | cut -f1 \
  | while read -r t; do echo "$t $(mysql -N "$1" -e "select count(*) from \`$t\`")"; done
SH
echo "    $(du -h "$WORK/dump.sql.gz" | cut -f1) compressed, $(wc -l < "$WORK/source-counts" | tr -d ' ') tables (${SECONDS}s)"

echo "2/4 Uploading to s3://$BUCKET/$KEY..."
aws s3 cp "$WORK/dump.sql.gz" "s3://$BUCKET/$KEY" --only-show-errors
URL=$(aws s3 presign "s3://$BUCKET/$KEY" --expires-in 3600)

# Runs inside the web container, as root. DB_* come from the task's RDS secret.
cat > "$WORK/restore.sh" <<'SH'
set -eu
trap '[ $? -eq 0 ] || echo RESTORE_FAILED' EXIT
MODE=$1; TARGET=$2; URL=$3
[ -n "$TARGET" ] || TARGET=$DB_DATABASE
if [ "$MODE" = scratch ] && [ "$TARGET" = "$DB_DATABASE" ]; then echo "Refusing: $TARGET is the app's own database" >&2; exit 1; fi
if [ "$MODE" = replace ] && [ "$TARGET" != "$DB_DATABASE" ]; then echo "Refusing: $TARGET is not the app's database" >&2; exit 1; fi
command -v mariadb >/dev/null || { export DEBIAN_FRONTEND=noninteractive; apt-get update -qq && apt-get install -y -qq --no-install-recommends mariadb-client >/dev/null; }
curl -fsS -o /tmp/rds-ca.pem "https://truststore.pki.rds.amazonaws.com/${AWS_REGION:-eu-west-2}/${AWS_REGION:-eu-west-2}-bundle.pem"
export MYSQL_PWD="$DB_PASSWORD"
m() { mariadb --ssl-ca=/tmp/rds-ca.pem -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$@"; }
m -e "DROP DATABASE IF EXISTS \`$TARGET\`; CREATE DATABASE \`$TARGET\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
curl -fsS "$URL" | gunzip | m "$TARGET"
echo COUNTS_BEGIN
m -N "$TARGET" -e "show full tables where Table_type = 'BASE TABLE'" | cut -f1 \
  | while read -r t; do echo "$t $(m -N "$TARGET" -e "select count(*) from \`$t\`")"; done
echo COUNTS_END
echo RESTORE_OK
SH

echo "3/4 Restoring with a one-off $ENV_NAME task..."
# A one-off task from the web task definition: same image, RDS secret and network. It runs to completion
# and logs to CloudWatch (ECS Exec sessions kill long-running commands when they close).
SERVICE=internal-tools-web-$ENV_NAME
TASK_DEF=$(aws ecs describe-services --cluster "$CLUSTER" --services "$SERVICE" --query 'services[0].taskDefinition' --output text)
CP=$(aws ecs describe-services --cluster "$CLUSTER" --services "$SERVICE" --query 'services[0].capacityProviderStrategy[0].capacityProvider' --output text)
B64=$(base64 < "$WORK/restore.sh" | tr -d '\n')
OVERRIDES=$(jq -n --arg cmd "echo $B64 | base64 -d > /tmp/restore.sh && sh /tmp/restore.sh $MODE '$TARGET_DB' '$URL'" \
  '{containerOverrides: [{name: "app", command: ["sh", "-c", $cmd]}]}')
TASK=$(aws ecs run-task --cluster "$CLUSTER" --task-definition "$TASK_DEF" --capacity-provider-strategy "capacityProvider=$CP" \
  --overrides "$OVERRIDES" --started-by migrate-data --query 'tasks[0].taskArn' --output text)
[ -n "$TASK" ] && [ "$TASK" != "None" ] || { echo "The task did not start (aws ecs run-task returned nothing)" >&2; exit 1; }
aws ecs wait tasks-stopped --cluster "$CLUSTER" --tasks "$TASK"
EXIT_CODE=$(aws ecs describe-tasks --cluster "$CLUSTER" --tasks "$TASK" --query 'tasks[0].containers[0].exitCode' --output text)
LOG_GROUP=$(aws ecs describe-task-definition --task-definition "$TASK_DEF" --query 'taskDefinition.containerDefinitions[0].logConfiguration.options."awslogs-group"' --output text)
PREFIX=$(aws ecs describe-task-definition --task-definition "$TASK_DEF" --query 'taskDefinition.containerDefinitions[0].logConfiguration.options."awslogs-stream-prefix"' --output text)
aws logs get-log-events --log-group-name "$LOG_GROUP" --log-stream-name "$PREFIX/app/${TASK##*/}" --start-from-head \
  --query 'events[].message' --output text | tr '\t' '\n' > "$WORK/task.log"
if [ "$EXIT_CODE" != "0" ] || ! grep -q '^RESTORE_OK$' "$WORK/task.log"; then
  echo "Restore failed (exit code $EXIT_CODE):" >&2; cat "$WORK/task.log" >&2; exit 1
fi
sed -n '/^COUNTS_BEGIN$/,/^COUNTS_END$/p' "$WORK/task.log" | sed '1d;$d' > "$WORK/target-counts"
echo "    restored (${SECONDS}s total)"

echo "4/4 Row counts, droplet vs AWS:"
if diff <(sort "$WORK/source-counts") <(sort "$WORK/target-counts") > "$WORK/diff"; then
  echo "    All $(wc -l < "$WORK/source-counts" | tr -d ' ') tables match."
else
  echo "    Differences (< droplet, > AWS):"; sed 's/^/    /' "$WORK/diff"
  exit 1
fi
for t in users time_entries projects clients; do grep "^$t " "$WORK/source-counts" | sed 's/^/    /'; done
echo "Done in ${SECONDS}s."
