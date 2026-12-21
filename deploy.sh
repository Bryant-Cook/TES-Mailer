#!/bin/bash
# Lint every PHP file with the server's PHP 8.3, then deploy TES Mailer to the live site.
# Usage: ./deploy.sh
set -euo pipefail
cd "$(dirname "$0")"
# Relative to the server account's home folder, where ssh starts.
DEST=theepicstorm.com/wp-content/plugins/tes-mailer
# Lint first, on the server's PHP 8.3, and stop before upload if any file fails.
# A parse error in a live plugin file takes the whole site down.
FAILED=0
for f in tes-mailer.php includes/*.php templates/woocommerce/emails/*.php; do
  if ! ssh wp-epic-storm "/usr/local/php83/bin/php -l" < "$f" 2>/dev/null | grep -q '^No syntax errors'; then
    echo "Lint failed: $f"; FAILED=1
  fi
done
[ "$FAILED" -eq 0 ] || { echo "Not deployed."; exit 1; }
COPYFILE_DISABLE=1 tar --no-xattrs -czf - --exclude .git --exclude deploy.sh --exclude README.md . \
  | ssh wp-epic-storm "mkdir -p $DEST && tar xzf - -C $DEST && cd $DEST && for f in tes-mailer.php includes/*.php templates/woocommerce/emails/*.php; do /usr/local/php83/bin/php -l \$f | grep -v '^No syntax errors' || true; done; echo 'Deployed TES Mailer.'" 2>&1 | grep -v "post-quantum\|store now\|server may need"
