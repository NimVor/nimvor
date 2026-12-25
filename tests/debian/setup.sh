#!/usr/bin/env bash
#
# Runs inside a Debian test VM (12 and 13): installs what the real-host tests
# use, the way an administrator would, and starts the services. Writes the PHP
# version websites are tested with to /etc/nimvor-ci-php.
#   Debian 12 ships PHP 8.2: PHP 8.3 comes from packages.sury.org (the Debian
#             counterpart of the ondrej/php PPA).
#   Debian 13 ships PHP 8.4: the distribution's own PHP.
# Debian is not a supported NimVor platform yet: this script exists to find out
# what a Debian installation lacks. It has not been run on a real VM before
# CI first runs it; expect to adjust package names.

set -Eeuo pipefail
export DEBIAN_FRONTEND=noninteractive
. /etc/os-release

systemctl stop unattended-upgrades apt-daily.timer apt-daily-upgrade.timer 2>/dev/null || true
while fuser /var/lib/dpkg/lock-frontend /var/lib/apt/lists/lock >/dev/null 2>&1; do sleep 2; done

apt-get update -q
apt-get install -y -q --no-install-recommends ca-certificates curl gnupg lsb-release
if [[ $VERSION_ID == 12 ]]; then
    curl -fsSL -o /tmp/sury-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
    dpkg -i /tmp/sury-keyring.deb
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list
    apt-get update -q
    php=8.3
else
    apt-get install -y -q --no-install-recommends php-cli
    php=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
fi
echo "$php" > /etc/nimvor-ci-php
# A container runtime for the container module's real-host test (the distribution's own docker.io, as NimVor installs it).
# Its own line so a missing package does not stop the rest (the test then reports it as skipped).
apt-get install -y -q --no-install-recommends docker.io || echo 'docker.io is not available'
systemctl enable --now docker || true
apt-get install -y -q --no-install-recommends python3 python3-venv

echo "postfix postfix/main_mailer_type select Internet Site" | debconf-set-selections
echo "postfix postfix/mailname string ci.nimvor.test" | debconf-set-selections
echo "roundcube-core roundcube/dbconfig-install boolean false" | debconf-set-selections
apt-get install -y -q --no-install-recommends \
    nginx mariadb-server mariadb-client redis-server memcached pure-ftpd bind9 bind9-utils \
    postfix dovecot-imapd dovecot-lmtpd dovecot-sieve opendkim opendkim-tools rspamd \
    ufw fail2ban openssh-server git curl rsync openssl ca-certificates unzip \
    roundcube-core roundcube-sqlite3 roundcube-plugins awstats clamav ffmpeg bubblewrap gcc libc6-dev nftables python3 python3-venv \
    "php${php}-cli" "php${php}-fpm" "php${php}-mysql" "php${php}-sqlite3" "php${php}-mbstring" \
    "php${php}-xml" "php${php}-curl" "php${php}-zip" "php${php}-intl"
# ModSecurity (the connector is packaged from Ubuntu 24.04; its real-host
# test has nothing to check where it is missing).
apt-get install -y -q --no-install-recommends libnginx-mod-http-modsecurity modsecurity-crs \
    || echo "ModSecurity for Nginx is not packaged here"
# The panel's CLI is PHP >= 8.3 (on 22.04 the PPA's version).
update-alternatives --set php "/usr/bin/php${php}" 2>/dev/null || true
command -v composer >/dev/null || curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

systemctl enable --now mariadb redis-server memcached nginx "php${php}-fpm" ssh named
ufw allow 22/tcp
ufw --force enable
systemctl restart fail2ban
nginx -t
mysql -e 'select version()'
echo "PHP for websites: $php ($(php -r 'echo PHP_VERSION;') for the CLI)"
