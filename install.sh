#!/usr/bin/env bash
# Interactive local install; installed copy updates from GitHub by default.
set -Eeuo pipefail
umask 022
[[ $EUID -eq 0 ]] || { echo 'Run install.sh as root.' >&2; exit 1; }
ScriptDir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
Files=(bitrix_redis_cleanup.php install.sh README.md README.en.md LICENSE .gitignore)
CronFile=/etc/cron.d/bitrix-redis-cleanup
TempDir=''; Staged=(); CronTmp=''
cleanup(){ local f; for f in "${Staged[@]}"; do rm -f -- "$f"; done; [[ -z "$TempDir" ]] || rm -rf -- "$TempDir"; [[ -z "$CronTmp" ]] || rm -f -- "$CronTmp"; }
trap cleanup EXIT
error(){ printf 'ERROR: %s\n' "$*" >&2; exit 1; }
ask(){ local response; read -r -p "$1 [y/N]: " response || error 'Confirmation unavailable'; [[ "$response" =~ ^([yY]|[yY][eE][sS])$ ]]; }
[[ -t 0 ]] || error 'Interactive terminal required'
for tool in php sha256sum stat install runuser realpath mktemp flock; do command -v "$tool" >/dev/null || error "Missing command: $tool"; done
id bitrix >/dev/null 2>&1 || error 'User bitrix not found'
BitrixGroup=$(id -gn bitrix)
PHPBin=$(realpath "$(command -v php)")
SourceDir=${BITRIX_REDIS_CLEANUP_SOURCE_DIR:-$ScriptDir}
Remote=no; Disable=no; Installed=no
if [[ -d "$ScriptDir/state" && -f "$ScriptDir/bitrix_redis_cleanup.php" && -f "$ScriptDir/bitrix_redis_cleanup.log" ]]; then Installed=yes; fi
case "${1:-}" in
    '') if [[ "$Installed" == yes && -z "${BITRIX_REDIS_CLEANUP_SOURCE_DIR:-}" ]]; then Remote=yes; fi;;
    --github) Remote=yes;; # compatibility with the first installer
    --disable-cron) Disable=yes;;
    *) error 'Usage: install.sh [--disable-cron]';;
esac
[[ $# -le 1 ]] || error 'Too many arguments'
if [[ -n "${BITRIX_REDIS_CLEANUP_INSTALL_DIR:-}" ]]; then
    InstallDir=$BITRIX_REDIS_CLEANUP_INSTALL_DIR
elif [[ "$Installed" == yes ]]; then
    InstallDir=$ScriptDir
else
    read -r -p "Installation directory (Enter = $ScriptDir): " InstallDir
    InstallDir=${InstallDir:-$ScriptDir}
fi
InstallDir=${InstallDir%/}
[[ "$InstallDir" =~ ^/[a-zA-Z0-9_./-]+$ && "$InstallDir" != '/' && "$(realpath -ms -- "$InstallDir")" == "$InstallDir" ]] || error 'Use a canonical absolute path without spaces'
[[ "$InstallDir" != /home/bitrix/www && "$InstallDir" != /home/bitrix/www/* ]] || error 'Do not install in the webroot'
[[ "$PHPBin" =~ ^/[a-zA-Z0-9_./-]+$ ]] || error 'Unsupported PHP path'
# Do not install root-managed executable files under writable or symlinked parents.
secure_dir(){ local d=$1 mode; [[ -d "$d" && ! -L "$d" && $(stat -c %u -- "$d") == 0 ]] || error "Unsafe directory (must be root-owned, no symlink): $d"; mode=$(stat -c %a -- "$d"); (( (8#$mode & 0022) == 0 )) || error "Directory is group/world writable: $d. Review its permissions or choose another path."; }
verify_path(){ local d=/ part; local -a parts; IFS=/ read -ra parts <<< "${1#/}"; secure_dir /; for part in "${parts[@]}"; do d=${d%/}/$part; if [[ -e "$d" || -L "$d" ]]; then secure_dir "$d"; fi; done; }
verify_path "$InstallDir"
if [[ "$Disable" == yes ]]; then
    [[ -f "$CronFile" && ! -L "$CronFile" ]] || { echo 'No managed cron file.'; exit 0; }
    grep -Fxq "# install_dir=$InstallDir" "$CronFile" || error 'Cron file belongs to another installation'
    if ask 'Remove the managed cron job?'; then rm -- "$CronFile"; echo 'Cron removed. Files/logs/state retained.'; fi
    exit 0
fi
DefaultRoot=/home/bitrix/www
read -r -p "Bitrix document root [$DefaultRoot]: " BitrixRoot
BitrixRoot=${BitrixRoot:-$DefaultRoot}; BitrixRoot=${BitrixRoot%/}
[[ "$BitrixRoot" =~ ^/[a-zA-Z0-9_./-]+$ && "$BitrixRoot" != '/' && "$(realpath -ms -- "$BitrixRoot")" == "$BitrixRoot" ]] || error 'Use a canonical absolute Bitrix root without spaces'
[[ "$InstallDir" != "$BitrixRoot" && "$InstallDir" != "$BitrixRoot/"* ]] || error 'Do not install inside the webroot'
if [[ "$Remote" == yes ]]; then
    command -v curl >/dev/null && command -v tar >/dev/null || error 'curl and tar required'
    TempDir=$(mktemp -d); archive=$TempDir/source.tar.gz; SourceDir=$TempDir/source; mkdir "$SourceDir"
    URL=https://github.com/avmaksimov/bitrix-redis-cleanup/archive/refs/heads/main.tar.gz
    echo "Downloading $URL (review remote source before approving root installation)"
    curl --fail --location --show-error --silent --retry 2 -o "$archive" "$URL"
    # Only extract named files, never archive paths, links or arbitrary tree entries.
    for name in "${Files[@]}"; do tar -xOzf "$archive" "bitrix-redis-cleanup-main/$name" > "$SourceDir/$name" || error "Missing remote file $name"; done
fi
for name in "${Files[@]}"; do [[ -f "$SourceDir/$name" && ! -L "$SourceDir/$name" ]] || error "Missing/unsafe source: $name"; done
bash -n "$SourceDir/install.sh"
"$PHPBin" -l "$SourceDir/bitrix_redis_cleanup.php"
hash_file(){ local s; s=$(sha256sum -- "$1"); printf '%s' "${s%% *}"; }
Chosen=()
printf 'Destination: %s\nPlanned program changes (SHA-256):\n' "$InstallDir"
for name in "${Files[@]}"; do
    target=$InstallDir/$name
    if [[ -L "$target" || ( -e "$target" && ! -f "$target" ) ]]; then error "Unsafe target: $target"; fi
    if [[ -f "$target" && ( $(stat -c %u -- "$target") != 0 || $(stat -c %h -- "$target") != 1 ) ]]; then error "Unsafe owner/link count: $target"; fi
    if [[ ! -f "$target" ]]; then printf '  ADDED      %s\n' "$name"; Chosen+=("$name")
    elif [[ $(hash_file "$target") != $(hash_file "$SourceDir/$name") ]]; then printf '  CHANGED    %s\n' "$name"; Chosen+=("$name")
    else printf '  UNCHANGED  %s\n' "$name"; fi
done
printf 'Runtime: state/, bitrix_redis_cleanup.log, bitrix_redis_cleanup.log.1 (existing contents preserved).\n'
if [[ -f "$InstallDir/cleanup.php" ]]; then echo 'Pilot cleanup.php will be left untouched; no cron entry will use it.'; fi
ask 'Apply installation/update and runtime permissions?' || { echo 'Cancelled.'; exit 0; }
mkdir -p -- "$InstallDir"; verify_path "$InstallDir"; chmod 755 -- "$InstallDir"
runuser -u bitrix -- test -x "$InstallDir" || error "User bitrix cannot access installation directory: $InstallDir (check parent permissions or choose another path)"
# Stage all changes and verify content before replacing program files.
for name in "${Chosen[@]}"; do
    tmp=$(mktemp "$InstallDir/.new.XXXXXXXX"); Staged+=("$tmp")
    install -o root -g root -m 0644 -- "$SourceDir/$name" "$tmp"
    [[ $(hash_file "$tmp") == $(hash_file "$SourceDir/$name") ]] || error "Staged hash mismatch: $name"
done
for i in "${!Chosen[@]}"; do mv -fT -- "${Staged[$i]}" "$InstallDir/${Chosen[$i]}"; done
Staged=()
for name in "${Files[@]}"; do
    [[ -f "$InstallDir/$name" && ! -L "$InstallDir/$name" ]] || error "Unsafe installed file: $name"
    chown root:root -- "$InstallDir/$name"; chmod 644 -- "$InstallDir/$name"
done
chmod 755 -- "$InstallDir/install.sh"
state=$InstallDir/state
[[ ! -L "$state" && ( ! -e "$state" || -d "$state" ) ]] || error 'Unsafe state path'
install -d -m 0750 -o bitrix -g "$BitrixGroup" -- "$state"
for name in bitrix_redis_cleanup.log bitrix_redis_cleanup.log.1; do
    f=$InstallDir/$name
    [[ ! -L "$f" && ( ! -e "$f" || -f "$f" ) ]] || error "Unsafe log path: $f"
    if [[ -e "$f" && $(stat -c %h -- "$f") != 1 ]]; then error "Unsafe log hard link: $f"; fi
    if [[ ! -e "$f" ]]; then install -m 0640 -o bitrix -g "$BitrixGroup" /dev/null "$f"; else chown bitrix:"$BitrixGroup" -- "$f"; chmod 0640 -- "$f"; fi
done
# Never enroll an incompatible or inaccessible profile into cron.
runuser -u bitrix -- "$PHPBin" "$InstallDir/bitrix_redis_cleanup.php" --self-test
if ! runuser -u bitrix -- "$PHPBin" "$InstallDir/bitrix_redis_cleanup.php" "--root=$BitrixRoot" --check; then
    echo 'Installed, but compatibility check failed. Cron not changed.' >&2; exit 1
fi
echo 'Compatibility check passed. Run diagnostics before enabling recurring deletion.'
if [[ -e "$CronFile" || -L "$CronFile" ]]; then
    [[ -f "$CronFile" && ! -L "$CronFile" ]] || error 'Unsafe cron file'
    grep -Fxq "# install_dir=$InstallDir" "$CronFile" || error 'Existing cron belongs to another installation'
    echo 'Managed cron already exists. Current configuration:'; cat -- "$CronFile"
fi
if ask 'Configure/replace automatic CHILD index cleanup in cron (writes to Redis)?'; then
    read -r -p 'Daily cleanup time [02:15]: ' schedule; schedule=${schedule:-02:15}
    [[ "$schedule" =~ ^([0-9]{1,2}):([0-9]{2})$ ]] || error 'Use HH:MM (24-hour clock)'
    hour=$((10#${BASH_REMATCH[1]})); minute=$((10#${BASH_REMATCH[2]}))
    (( minute <= 59 && hour <= 23 )) || error 'Invalid cron time'
    echo "Schedule: $minute $hour * * * (server timezone), up to 30 min each run."
    echo 'Only v1.1 child indexes; parent/legacy jobs are never scheduled.'
    if ask 'Enable this schedule?'; then
        [[ -d /etc/cron.d && ! -L /etc/cron.d ]] || error '/etc/cron.d missing or unsafe'
        CronTmp=$(mktemp /etc/cron.d/.bitrix-redis-cleanup.XXXXXXXX)
        {
            echo '# Managed by bitrix-redis-cleanup/install.sh'
            echo "# install_dir=$InstallDir"
            echo 'SHELL=/bin/bash'
            echo 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'
            printf '%s %s * * * bitrix %s %s/bitrix_redis_cleanup.php --root=%s --mode=children --apply --resume --limit=500000 --seconds=1800 >/dev/null\n' "$minute" "$hour" "$PHPBin" "$InstallDir" "$BitrixRoot"
        } > "$CronTmp"
        chown root:root "$CronTmp"; chmod 0644 "$CronTmp"; mv -fT "$CronTmp" "$CronFile"; CronTmp=''
        echo "Cron configured: $CronFile"
        if command -v systemctl >/dev/null && ! systemctl is-active --quiet crond; then echo 'WARNING: crond is not active (check systemctl status crond).'; fi
    fi
else echo 'Cron unchanged.'; fi
printf 'Installation complete. Diagnostic command:\nrunuser -u bitrix -- %s %s/bitrix_redis_cleanup.php --root=%s --limit=1000 --seconds=60\n' "$PHPBin" "$InstallDir" "$BitrixRoot"
