#!/usr/bin/env bash
# /usr/local/sbin/mm-backup  (root:root 0700), run by mm-backup.timer as root.
#
# Threat model: an attacker with web-server (www-data) access must not be
# able to READ or DELETE backups.
#  - Credentials live in /etc/mm-backup/ (root:root 0600). www-data can't read them.
#  - Data is encrypted HERE with an age PUBLIC key. The private key is kept
#    offline, so even someone who obtains a backup object can't decrypt it.
#  - The IAM user can only s3:PutObject (see s3-backup-writer-policy.json):
#    no Get, no List, no Delete.
#  - The bucket has Versioning + Object Lock (COMPLIANCE mode, 30 days), so
#    not even the AWS root account can delete or overwrite a backup early.
set -euo pipefail
umask 077

source /etc/mm-backup/backup.env   # AGE_RECIPIENT, S3_BUCKET, S3_PREFIX, AWS_* , APP_DIR

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
WORK="$(mktemp -d /var/backups/mm.XXXXXX)"
trap 'rm -rf "$WORK"' EXIT

# 1. Database: consistent snapshot using a read-only DB user (SELECT, SHOW VIEW,
#    TRIGGER, LOCK TABLES). Its credentials are in a root-only my.cnf.
mysqldump --defaults-extra-file=/etc/mm-backup/my.cnf \
    --single-transaction --quick --routines --triggers mm_miners \
  | gzip -9 \
  | age -r "$AGE_RECIPIENT" > "$WORK/db-$STAMP.sql.gz.age"

# 2. Private uploads (avatars live outside the web root, in storage/app/private).
tar -C "$APP_DIR/storage/app" -czf - private \
  | age -r "$AGE_RECIPIENT" > "$WORK/files-$STAMP.tar.gz.age"

# 3. Upload. Object Lock buckets require an integrity checksum on PUT.
for f in "$WORK"/*.age; do
  aws s3 cp "$f" "s3://$S3_BUCKET/$S3_PREFIX/$(basename "$f")" \
      --checksum-algorithm SHA256 --only-show-errors
done

echo "mm-backup: uploaded $STAMP"
