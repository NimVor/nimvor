#!/usr/bin/env bash
#
# Runs inside the AlmaLinux test VM: installs what the real-host tests use,
# the way an administrator would (base repositories, EPEL, Remi for PHP,
# Rspamd's repository), and starts the services. RHEL 10 ships Valkey
# instead of Redis.

set -Eeuo pipefail
major=$(. /etc/os-release; echo "${VERSION_ID%%.*}")
dnf install -y -q epel-release dnf-plugins-core
dnf config-manager --set-enabled crb
dnf install -y -q "https://rpms.remirepo.net/enterprise/remi-release-${major}.rpm"
curl -fsSL -o /etc/yum.repos.d/rspamd.repo "https://rspamd.com/rpm-stable/centos-${major}/rspamd.repo"
rpm --import https://rspamd.com/rpm/gpg.key
redis=redis
[[ $major -ge 10 ]] && redis=valkey
if [[ $major == 9 ]]; then
    # The panel's own PHP (8.3); websites use Remi's parallel versions.
    dnf module reset -y -q php
    dnf module enable -y -q php:remi-8.3
fi
dnf install -y -q --setopt=install_weak_deps=False \
    nginx mariadb-server mariadb "$redis" memcached pure-ftpd bind bind-utils \
    postfix dovecot dovecot-pigeonhole opendkim opendkim-tools rspamd \
    firewalld fail2ban fail2ban-systemd openssh-server git tar rsync curl openssl \
    policycoreutils-python-utils dnf-utils roundcubemail clamav bubblewrap gcc nftables python3 \
    php-cli php-pdo php-mbstring php-sodium \
    php83-php-fpm php83-php-cli php83-php-mysqlnd php83-php-pdo php83-php-mbstring php83-php-xml \
    php83-php-intl php83-php-zip php83-php-gd php83-php-curl php83-php-opcache
# Django and FastAPI need Python 3.12 or newer (RHEL 9's default is 3.9; 10 ships 3.12).
[[ $major -ge 10 ]] || dnf install -y -q python3.12
# FFmpeg from EPEL (ffmpeg-free); its own line so a missing package does not
# stop the rest (the FFmpeg real-host test then reports it).
dnf install -y -q ffmpeg-free || echo 'ffmpeg-free is not available'
# AWStats: EPEL 10 no longer carries it (the AWStats real-host test then
# notes that it is not packaged).
dnf install -y -q awstats || echo 'awstats is not available'
# Podman, the container runtime of RHEL-family systems, for the container module's real-host test (it needs no daemon).
# Its own line so a missing package does not stop the rest (the test then reports it as skipped).
dnf install -y -q podman || echo 'podman is not available'
command -v composer >/dev/null || dnf install -y -q composer || true
# The cloud images install packages without the rpm SELinux plugin applying the policy's labels, so the
# directories the packages created (Postfix's /var/lib/postfix, Rspamd's, Dovecot's ...) carry the parent's
# label and the daemons are refused (Postfix: "cannot create file exclusively: master.lock"). A real server
# labels them during installation; the test VM does it here.
restorecon -R /var/lib /var/spool /var/log /etc /usr/sbin /usr/libexec /usr/lib/systemd 2>/dev/null || true
# Postfix creates /var/lib/postfix itself on its first start (when the package did not), as an unconfined
# process, so it would get the parent's label; create the folders now and label them from the policy.
mkdir -p /var/lib/postfix /var/spool/postfix
restorecon -R /var/lib/postfix /var/spool/postfix 2>&1 | tail -3 || true
ls -dZ /var/lib/postfix /var/spool/postfix || true
# Rspamd's service account: its package creates it with systemd-sysusers or a scriptlet; make sure it exists
# (the unit fails with "Failed to determine user credentials" otherwise) and show what the unit expects.
systemd-sysusers 2>&1 | tail -2 || true
rsp=$(systemctl show -p User --value rspamd.service 2>/dev/null)
echo "rspamd.service runs as: ${rsp:-root}"
if [[ -n $rsp ]] && ! getent passwd "$rsp" >/dev/null; then
    useradd --system --user-group --home-dir /var/lib/rspamd --shell /sbin/nologin "$rsp" || true
fi
getent passwd "${rsp:-root}" || true
install -d -o "${rsp:-root}" -g "${rsp:-root}" /var/lib/rspamd /var/log/rspamd 2>/dev/null || true
restorecon -R /var/lib/rspamd /var/log/rspamd 2>/dev/null || true
systemctl enable --now mariadb "$redis" memcached nginx php83-php-fpm named firewalld fail2ban
firewall-cmd --permanent --add-service=ssh >/dev/null
firewall-cmd --reload >/dev/null
nginx -t
mysql -e 'select version()'
# Log denials that the policy normally hides (dontaudit), so CI shows them.
semodule -DB
getenforce
