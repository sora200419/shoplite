#!/bin/sh
# Starts SeaweedFS with S3 access control. The identities file is written here, inside the
# container, from S3_ACCESS_KEY / S3_SECRET_KEY (root .env), so no key is ever in git.
#   shoplite  - the app's key: create the bucket, read and write objects in it
#   anonymous - everyone else (the browser showing product images): read objects only
# Browsers upload with URLs the app presigns, so they write as "shoplite" without the key.
set -eu

bucket="${S3_BUCKET:-shoplite}"
: "${S3_ACCESS_KEY:?set S3_ACCESS_KEY in .env}"
: "${S3_SECRET_KEY:?set S3_SECRET_KEY in .env}"

# The values go into JSON below: allow only characters that need no escaping.
for value in "$bucket" "$S3_ACCESS_KEY" "$S3_SECRET_KEY"; do
  case "$value" in
    *[!A-Za-z0-9_-]*)
      echo "seaweedfs entrypoint: S3_BUCKET, S3_ACCESS_KEY and S3_SECRET_KEY may only contain A-Z a-z 0-9 _ -" >&2
      exit 1
      ;;
  esac
done

config=/etc/seaweedfs/s3.json
mkdir -p /etc/seaweedfs
umask 077
cat >"$config" <<EOF
{
  "identities": [
    {
      "name": "shoplite",
      "credentials": [{ "accessKey": "$S3_ACCESS_KEY", "secretKey": "$S3_SECRET_KEY" }],
      "actions": ["Admin:$bucket", "Read:$bucket", "Write:$bucket", "List:$bucket", "Tagging:$bucket"]
    },
    {
      "name": "anonymous",
      "actions": ["Read:$bucket"]
    }
  ]
}
EOF

exec weed server -dir=/data -s3 -s3.port=8333 -s3.config="$config" -s3.iam=false \
  -s3.allowedOrigins="${S3_ALLOWED_ORIGINS:?set S3_ALLOWED_ORIGINS}"
