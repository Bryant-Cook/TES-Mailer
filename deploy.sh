#!/bin/bash
# Deploy TES Mailer to the live site and lint every PHP file with the server's PHP 8.3.
# Usage: ./deploy.sh
set -euo pipefail
cd "$(dirname "$0")"
DEST=~/theepicstorm.com/wp-content/plugins/tes-mailer
COPYFILE_DISABLE=1 tar --no-xattrs -czf - --exclude .git --exclude deploy.sh --exclude README.md . \
  | ssh wp-epic-storm "mkdir -p $DEST && tar xzf - -C $DEST && cd $DEST && for f in tes-mailer.php includes/*.php templates/woocommerce/emails/*.php; do /usr/local/php83/bin/php -l \$f | grep -v '^No syntax errors' || true; done; echo 'Deployed TES Mailer.'" 2>&1 | grep -v "post-quantum\|store now\|server may need"
