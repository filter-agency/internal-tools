#!/usr/bin/env bash
# Copy secrets from the droplet into an AWS Secrets Manager app secret (the APP_SECRETS JSON),
# so no value is pasted into chat or Slack. Values are never printed.
#
# Usage: deploy/aws/copy-droplet-secrets.sh <production|staging> <secret-id> [--apply]
#   Without --apply it only lists each key as add / change / same.
#   Needs: AWS credentials for the account (aws sso login), root SSH to the droplet, jq.
set -euo pipefail

usage="usage: $0 <production|staging> <secret-id> [--apply]"
ENV_NAME=${1:?$usage}
SECRET_ID=${2:?$usage}
APPLY=${3:-}
REGION=${AWS_REGION:-eu-west-2}
DROPLET=${DROPLET:-root@159.65.19.139}
APP_DIR=/var/www/internal.filter.agency

case "$ENV_NAME" in
  production) KEYS="APP_KEY PASSPORT_PRIVATE_KEY PASSPORT_PUBLIC_KEY GOOGLE_CLIENT_ID GOOGLE_CLIENT_SECRET ASANA_CLIENT_ID ASANA_CLIENT_SECRET BREATHE_API_KEY BREATHE_BASE_URL SLACK_BOT_USER_OAUTH_TOKEN" ;;
  # Staging keeps its own APP_KEY, Passport keys and Google client; it only shares the Asana app.
  staging) KEYS="ASANA_CLIENT_ID ASANA_CLIENT_SECRET" ;;
  *) echo "$usage" >&2; exit 1 ;;
esac
if [ -n "$APPLY" ] && [ "$APPLY" != "--apply" ]; then echo "$usage" >&2; exit 1; fi

# Read the values on the droplet: .env via the app's own dotenv parser, Passport keys from storage/.
# shellcheck disable=SC2086
DROPLET_JSON=$(ssh -o BatchMode=yes "$DROPLET" "cd $APP_DIR && php -- $KEYS" <<'PHP'
<?php
require 'vendor/autoload.php';
$env = Dotenv\Dotenv::parse(file_get_contents('.env'));
$files = ['PASSPORT_PRIVATE_KEY' => 'storage/oauth-private.key', 'PASSPORT_PUBLIC_KEY' => 'storage/oauth-public.key'];
$out = [];
foreach (array_slice($argv, 1) as $k) {
    $v = isset($files[$k]) ? file_get_contents($files[$k]) : ($env[$k] ?? '');
    if ($v === false || trim($v) === '') { fwrite(STDERR, "Missing on the droplet: $k\n"); exit(1); }
    $out[$k] = $v;
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP
)

CURRENT_JSON=$(aws secretsmanager get-secret-value --region "$REGION" --secret-id "$SECRET_ID" \
  --query SecretString --output text)
export DROPLET_JSON CURRENT_JSON

# Fail early if the AWS secret is not a JSON object (the entrypoint expects one).
jq -en 'env.CURRENT_JSON | fromjson | type == "object"' >/dev/null \
  || { echo "Secret $SECRET_ID is not a JSON object" >&2; exit 1; }

echo "Secret $SECRET_ID ($REGION), keys from $DROPLET:"
jq -rn '(env.CURRENT_JSON | fromjson) as $cur | (env.DROPLET_JSON | fromjson) as $new
  | $new | keys[] as $k
  | "  \($k): \(if $cur[$k] == null then "add" elif $cur[$k] == $new[$k] then "same" else "change" end)"'

if [ "$APPLY" != "--apply" ]; then
  echo "Dry run: nothing written. Re-run with --apply to write."
  exit 0
fi

# Write via a private temp file, so values are not on the aws command line (visible in ps).
TMP=$(mktemp)
chmod 600 "$TMP"
trap 'rm -f "$TMP"' EXIT
jq -n '(env.CURRENT_JSON | fromjson) + (env.DROPLET_JSON | fromjson)' > "$TMP"
aws secretsmanager put-secret-value --region "$REGION" --secret-id "$SECRET_ID" \
  --secret-string "file://$TMP" --query VersionId --output text
echo "Written. Running tasks keep the old values until the service is redeployed (Deploy to AWS workflow)."
