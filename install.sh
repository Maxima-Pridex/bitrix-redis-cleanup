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
for tool in php sha256sum stat install runuser realpath mktemp flock timeout; do command -v "$tool" >/dev/null || error "Missing command: $tool"; done
PHPBin=$(realpath "$(command -v php)")
TimeoutBin=$(realpath "$(command -v timeout)")
[[ "$TimeoutBin" =~ ^/[a-zA-Z0-9_./-]+$ ]] || error 'Unsupported timeout path'
SourceDir=${BITRIX_REDIS_CLEANUP_SOURCE_DIR:-$ScriptDir}
Remote=no; Disable=no; ConfigureCron=no; Installed=no
if [[ -d "$ScriptDir/state" && -f "$ScriptDir/bitrix_redis_cleanup.php" && -f "$ScriptDir/bitrix_redis_cleanup.log" ]]; then Installed=yes; fi
case "${1:-}" in
    '') if [[ "$Installed" == yes && -z "${BITRIX_REDIS_CLEANUP_SOURCE_DIR:-}" ]]; then Remote=yes; fi;;
    --github) Remote=yes;; # compatibility with the first installer
    --disable-cron) Disable=yes;;
    --configure-cron) ConfigureCron=yes;;
    *) error 'Usage: install.sh [--configure-cron | --disable-cron]';;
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
Config=$InstallDir/config.json
ExistingInstall=no
if [[ -f "$Config" || ( -d "$InstallDir/state" && -f "$InstallDir/bitrix_redis_cleanup.php" && -f "$InstallDir/bitrix_redis_cleanup.log" ) ]]; then ExistingInstall=yes; fi
if [[ -e "$Config" || -L "$Config" ]]; then
    [[ -f "$Config" && ! -L "$Config" && $(stat -c %u -- "$Config") == 0 && $(stat -c %h -- "$Config") == 1 ]] || error 'Unsafe config.json'
    ConfigMode=$(stat -c %a -- "$Config"); (( (8#$ConfigMode & 0022) == 0 )) || error 'Unsafe config permissions'
fi
config_value(){
    [[ -f "$Config" ]] || return 0
    "$PHPBin" -r '$c=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(!is_array($c))exit(1); if(array_key_exists($argv[2],$c)){if(!is_string($c[$argv[2]])||$c[$argv[2]]==="")exit(1); echo $c[$argv[2]];}' "$Config" "$1"
}
BitrixRoot=$(config_value root) || error 'Invalid config root'
RunUser=$(config_value user) || error 'Invalid config user'
if [[ -z "$BitrixRoot" ]]; then
    read -r -p 'Bitrix document root [/home/bitrix/www]: ' BitrixRoot
    BitrixRoot=${BitrixRoot:-/home/bitrix/www}
fi
if [[ -z "$RunUser" ]]; then
    if [[ -d "$InstallDir/state" && -f "$InstallDir/bitrix_redis_cleanup.log" ]]; then
        RunUser=$(stat -c %U -- "$InstallDir/bitrix_redis_cleanup.log")
        echo "Existing runtime user: $RunUser"
    else
        read -r -p 'Runtime user [bitrix]: ' RunUser
        RunUser=${RunUser:-bitrix}
    fi
fi
[[ "$RunUser" =~ ^[a-zA-Z_][a-zA-Z0-9_.-]*$ ]] && id "$RunUser" >/dev/null 2>&1 || error 'Invalid runtime user'
[[ $(id -u "$RunUser") != 0 ]] || error 'Runtime user must not be root'
BitrixGroup=$(id -gn "$RunUser")
BitrixRoot=${BitrixRoot%/}
[[ "$BitrixRoot" =~ ^/[a-zA-Z0-9_./-]+$ && "$BitrixRoot" != '/' && "$(realpath -ms -- "$BitrixRoot")" == "$BitrixRoot" ]] || error 'Use a canonical absolute Bitrix root without spaces'
[[ "$InstallDir" != "$BitrixRoot" && "$InstallDir" != "$BitrixRoot/"* ]] || error 'Do not install inside the webroot'
if [[ "$Remote" == yes ]]; then
    command -v curl >/dev/null && command -v tar >/dev/null || error 'curl and tar required'
    TempDir=$(mktemp -d); archive=$TempDir/source.tar.gz; SourceDir=$TempDir/source; mkdir "$SourceDir"
    URL=https://github.com/avmaksimov/bitrix-redis-cleanup/archive/refs/heads/main.tar.gz
    echo
    echo "Downloading $URL (review remote source before approving root installation)"
    curl --fail --location --show-error --silent --retry 2 -o "$archive" "$URL"
    # Only extract named files, never archive paths, links or arbitrary tree entries.
    for name in "${Files[@]}"; do tar -xOzf "$archive" "bitrix-redis-cleanup-main/$name" > "$SourceDir/$name" || error "Missing remote file $name"; done
fi
for name in "${Files[@]}"; do [[ -f "$SourceDir/$name" && ! -L "$SourceDir/$name" ]] || error "Missing/unsafe source: $name"; done
printf '\n===== SOURCE VALIDATION =====\n'
bash -n "$SourceDir/install.sh"
"$PHPBin" -l "$SourceDir/bitrix_redis_cleanup.php"
hash_file(){ local s; s=$(sha256sum -- "$1"); printf '%s' "${s%% *}"; }
Chosen=()
printf '\n===== INSTALLATION / UPDATE =====\nDestination: %s\nPlanned program changes (SHA-256):\n' "$InstallDir"
for name in "${Files[@]}"; do
    target=$InstallDir/$name
    if [[ -L "$target" || ( -e "$target" && ! -f "$target" ) ]]; then error "Unsafe target: $target"; fi
    if [[ -f "$target" && ( $(stat -c %u -- "$target") != 0 || $(stat -c %h -- "$target") != 1 ) ]]; then error "Unsafe owner/link count: $target"; fi
    if [[ ! -f "$target" ]]; then printf '  ADDED      %s\n' "$name"; Chosen+=("$name")
    elif [[ $(hash_file "$target") != $(hash_file "$SourceDir/$name") ]]; then printf '  CHANGED    %s\n' "$name"; Chosen+=("$name")
    else printf '  UNCHANGED  %s\n' "$name"; fi
done
printf '\nRuntime: config.json, compatibility.json, state/, logs (existing contents preserved).\n\n'
ask 'Apply installation/update and runtime permissions?' || { echo 'Cancelled.'; exit 0; }
mkdir -p -- "$InstallDir"; verify_path "$InstallDir"; chmod 755 -- "$InstallDir"
runuser -u "$RunUser" -- test -x "$InstallDir" || error "User $RunUser cannot access installation directory: $InstallDir (check parent permissions or choose another path)"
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
install -d -m 0750 -o "$RunUser" -g "$BitrixGroup" -- "$state"
for name in bitrix_redis_cleanup.log bitrix_redis_cleanup.log.1; do
    f=$InstallDir/$name
    [[ ! -L "$f" && ( ! -e "$f" || -f "$f" ) ]] || error "Unsafe log path: $f"
    if [[ -e "$f" && $(stat -c %h -- "$f") != 1 ]]; then error "Unsafe log hard link: $f"; fi
    if [[ ! -e "$f" ]]; then install -m 0640 -o "$RunUser" -g "$BitrixGroup" /dev/null "$f"; else chown "$RunUser":"$BitrixGroup" -- "$f"; chmod 0640 -- "$f"; fi
done
# Root-owned settings: only add missing keys. Never execute Bitrix settings as root.
ConfigTmp=$(mktemp "$InstallDir/.new.XXXXXXXX"); Staged+=("$ConfigTmp")
"$PHPBin" -r '$p=$argv[1];$c=is_file($p)?json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR):[];if(!is_array($c))exit(1);$c += ["root"=>$argv[2],"user"=>$argv[3]];echo json_encode($c,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),PHP_EOL;' "$Config" "$BitrixRoot" "$RunUser" > "$ConfigTmp"
if [[ ! -f "$Config" ]] || ! "$PHPBin" -r '$c=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);exit(isset($c["root"],$c["user"])?0:1);' "$Config"; then
    chmod 0644 "$ConfigTmp"; mv -fT -- "$ConfigTmp" "$Config"
fi
# Never enroll an unknown core; a local profile can only be seeded from reviewed hashes.
printf '\n===== COMPATIBILITY CHECK =====\n'
ProfileStatus=0
"$PHPBin" "$InstallDir/bitrix_redis_cleanup.php" "--prepare-profile=$BitrixRoot" || ProfileStatus=$?
runuser -u "$RunUser" -- "$PHPBin" "$InstallDir/bitrix_redis_cleanup.php" --self-test
if [[ $ProfileStatus != 0 ]] || ! runuser -u "$RunUser" -- "$PHPBin" "$InstallDir/bitrix_redis_cleanup.php" "--root=$BitrixRoot" --check; then
    echo 'Installed, but compatibility not approved. Diagnostics only; cron not changed. Apply will fail closed.' >&2; exit 1
fi
echo 'Compatibility check passed.'
printf '\n===== AUTOMATIC CLEANUP (CRON) =====\n'
DefaultTime=02:15
Existing=no
CronMode=children
if [[ -e "$CronFile" || -L "$CronFile" ]]; then
    [[ -f "$CronFile" && ! -L "$CronFile" ]] || error 'Unsafe cron file'
    grep -Fxq "# install_dir=$InstallDir" "$CronFile" || error 'Existing cron belongs to another installation'
    # Match the installed script as a complete field, not a comment or a substring.
    CronEntry=$(awk -v script="$InstallDir/bitrix_redis_cleanup.php" '
        /^[[:space:]]*#/ {next}
        {for(i=7;i<=NF;i++) if($i==script){print;break}}
    ' "$CronFile")
    [[ -n "$CronEntry" && "$CronEntry" != *$'\n'* ]] || error 'Missing or ambiguous cleanup command in managed cron file; review manually'
    Existing=yes
    if [[ "$ConfigureCron" == yes ]]; then
        # Only explicit reconfiguration needs to parse the generated daily schedule.
        OldSchedule=$(awk '$1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ && $3=="*" && $4=="*" && $5=="*" {printf "%02d:%02d\n",$2,$1}' <<< "$CronEntry")
        [[ "$OldSchedule" =~ ^([0-9]{2}):([0-9]{2})$ ]] || error 'Unrecognized existing cron schedule; review manually'
        DefaultTime=$OldSchedule
        OldMode=$(awk '{for(i=7;i<=NF;i++) if($i ~ /^--mode=/) print substr($i,8)}' <<< "$CronEntry")
        [[ "$OldMode" == children || "$OldMode" == auto ]] || error 'Unrecognized existing cron mode; review manually'
        CronMode=$OldMode
        # Do not replace files containing other active commands or custom directives.
        awk -v script="$InstallDir/bitrix_redis_cleanup.php" '
            /^[[:space:]]*($|#)/ {next}
            /^SHELL=\/bin\/bash$/ || /^PATH=\/usr\/local\/sbin:\/usr\/local\/bin:\/usr\/sbin:\/usr\/bin:\/sbin:\/bin$/ {next}
            {found=0; for(i=7;i<=NF;i++) if($i==script) found=1; if(!found) exit 1}
        ' "$CronFile" || error 'Additional cron configuration detected; review manually'
    fi
fi
write_cron(){
    local schedule=$1 mode=$2 hour minute
    [[ "$mode" == children || "$mode" == auto ]] || error 'Invalid cron mode'
    [[ "$schedule" =~ ^([0-9]{1,2}):([0-9]{2})$ ]] || error 'Use HH:MM (24-hour clock)'
    hour=$((10#${BASH_REMATCH[1]})); minute=$((10#${BASH_REMATCH[2]}))
    (( minute <= 59 && hour <= 23 )) || error 'Invalid cron time'
    [[ -d /etc/cron.d && ! -L /etc/cron.d ]] || error '/etc/cron.d missing or unsafe'
    CronTmp=$(mktemp /etc/cron.d/.bitrix-redis-cleanup.XXXXXXXX)
    {
        echo '# Managed by bitrix-redis-cleanup/install.sh'
        echo "# install_dir=$InstallDir"
        echo 'SHELL=/bin/bash'
        echo 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'
        printf '%s %s * * * %s %s --verbose --kill-after=15s 1920s %s %s/bitrix_redis_cleanup.php --root=%s --mode=%s --apply --resume --limit=500000 --seconds=1800 >/dev/null\n' "$minute" "$hour" "$RunUser" "$TimeoutBin" "$PHPBin" "$InstallDir" "$BitrixRoot" "$mode"
    } > "$CronTmp"
    chown root:root "$CronTmp"; chmod 0644 "$CronTmp"; mv -fT "$CronTmp" "$CronFile"; CronTmp=''
    echo "Cron configured: $CronFile (daily $schedule, server timezone, mode=$mode)"
    if command -v systemctl >/dev/null && ! systemctl is-active --quiet crond && ! systemctl is-active --quiet cron; then echo 'WARNING: cron service not active.'; fi
}
# One common approval for new combined jobs or migration from children-only.
# A compatible local kernel cannot establish whether other applications share its Redis/SID.
confirm_auto(){
    echo 'Current cache format: v1.1 (compatible); obsolete v1 indexes can be removed.'
    echo 'Enable combined cleanup only if no old-format cache clients share this Redis database and SID.'
    ask 'Enable automatic daily cleanup of stale and obsolete cache indexes?'
}
if [[ "$ConfigureCron" == no && "$Existing" == yes ]]; then
    echo "Existing cron job retained: $CronFile"
    printf '%s\n' "$CronEntry"
    echo 'To change the schedule or enable combined cleanup: bash install.sh --configure-cron'
elif [[ "$ConfigureCron" == no && "$ExistingInstall" == yes ]]; then
    echo 'No managed cron job found. Automatic cleanup remains disabled.'
    echo 'To enable it: bash install.sh --configure-cron'
elif [[ "$Existing" == yes ]]; then
    echo "Existing daily cleanup: $DefaultTime (mode=$CronMode)."
    schedule=$DefaultTime
    read -r -p "Daily cleanup time [$DefaultTime]: " schedule; schedule=${schedule:-$DefaultTime}
    if [[ "$CronMode" == children ]]; then
        echo
        if confirm_auto; then CronMode=auto; fi
    fi
    if [[ "$schedule" == "$DefaultTime" && "$CronMode" == "$OldMode" ]]; then
        echo 'Cron unchanged.'
    else
        write_cron "$schedule" "$CronMode"
    fi
elif confirm_auto; then
    read -r -p "Daily cleanup time [$DefaultTime]: " schedule; schedule=${schedule:-$DefaultTime}
    write_cron "$schedule" auto
else echo 'Cron unchanged.'; fi
printf '\n===== INSTALLATION COMPLETE =====\nDiagnostic command:\nrunuser -u %s -- %s %s/bitrix_redis_cleanup.php --limit=1000 --seconds=60\n' "$RunUser" "$PHPBin" "$InstallDir"
