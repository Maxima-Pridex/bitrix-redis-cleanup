#!/usr/bin/env bash
# Interactive local install; installed copy updates from GitHub by default.
set -Eeuo pipefail
umask 022
[[ $EUID -eq 0 ]] || { echo 'Run install.sh as root.' >&2; exit 1; }
ScriptDir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
Files=(bitrix_redis_cleanup.php install.sh README.md README.en.md LICENSE .gitignore logrotate.conf)
CronFile=/etc/cron.d/bitrix-redis-cleanup
LogrotateFile=/etc/logrotate.d/bitrix-redis-cleanup
TempDir=''; Staged=(); CronTmp=''; LogrotateTmp=''
cleanup(){ local f; for f in "${Staged[@]}"; do rm -f -- "$f"; done; [[ -z "$TempDir" ]] || rm -rf -- "$TempDir"; [[ -z "$CronTmp" ]] || rm -f -- "$CronTmp"; [[ -z "$LogrotateTmp" ]] || rm -f -- "$LogrotateTmp"; }
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
error(){ printf 'ERROR: %s\n' "$*" >&2; exit 1; }
ask(){ local response; read -r -p "$1 [y/N]: " response || error 'Confirmation unavailable'; [[ "$response" =~ ^([yY]|[yY][eE][sS])$ ]]; }
[[ -t 0 ]] || error 'Interactive terminal required'
for tool in php sha256sum stat install runuser realpath mktemp flock timeout logrotate; do command -v "$tool" >/dev/null || error "Missing command: $tool"; done
PHPBin=$(realpath "$(command -v php)")
TimeoutBin=$(realpath "$(command -v timeout)")
[[ "$TimeoutBin" =~ ^/[a-zA-Z0-9_./-]+$ ]] || error 'Unsupported timeout path'
SourceDir=$ScriptDir
Remote=no
InternalHandoff=no
[[ $# -eq 0 ]] || error 'Usage: bash install.sh'
# Internal handoff only: the parent owns the downloaded archive and cleans it up.
if [[ -n "${BRC_INTERNAL_UPDATE_TARGET:-}" ]]; then
    InternalHandoff=yes
    InstallDir=$BRC_INTERNAL_UPDATE_TARGET
    unset BRC_INTERNAL_UPDATE_TARGET
    UpdateParent=$(dirname -- "$ScriptDir")
    [[ ${ScriptDir##*/} == source && ! -L "$UpdateParent" && $(stat -c '%u:%a' -- "$UpdateParent") == 0:700 && $(stat -c %u -- "$ScriptDir") == 0 ]] || error 'Unsafe downloaded installer directory'
    [[ -d "$InstallDir/state" && -f "$InstallDir/bitrix_redis_cleanup.php" && -f "$InstallDir/bitrix_redis_cleanup.log" ]] || error 'Invalid existing installation for update'
elif [[ -d "$ScriptDir/state" && -f "$ScriptDir/bitrix_redis_cleanup.php" && -f "$ScriptDir/bitrix_redis_cleanup.log" ]]; then
    Remote=yes; InstallDir=$ScriptDir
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
if [[ "$Remote" == yes ]]; then
    command -v curl >/dev/null && command -v tar >/dev/null || error 'curl and tar required'
    TempDir=$(mktemp -d); chmod 700 -- "$TempDir"; archive=$TempDir/source.tar.gz; SourceDir=$TempDir/source; mkdir "$SourceDir"
    URL=https://github.com/Maxima-Pridex/bitrix-redis-cleanup/archive/refs/heads/main.tar.gz
    echo
    echo "Downloading $URL"
    curl --fail --location --show-error --silent --retry 2 -o "$archive" "$URL"
    # Only extract named files, never archive paths, links or arbitrary tree entries.
    for name in "${Files[@]}"; do tar -xOzf "$archive" "bitrix-redis-cleanup-main/$name" > "$SourceDir/$name" || error "Missing remote file $name"; done
fi
# An older installed version may download only its own allowlisted filenames.
# Its secure, still-present GitHub archive contains the full new release. During
# handoff, recover newly added allowlisted files from that SAME archive, so a
# 1.2.4 -> 1.2.5 update does not require a manual ZIP download.
if [[ "$InternalHandoff" == yes ]]; then
    command -v tar >/dev/null || error 'tar required for upgrade handoff'
    HandoffArchive=$UpdateParent/source.tar.gz
    [[ -f "$HandoffArchive" && ! -L "$HandoffArchive" && $(stat -c %u -- "$HandoffArchive") == 0 ]] || error 'Missing/unsafe upgrade archive'
    for name in "${Files[@]}"; do
        if [[ ! -e "$SourceDir/$name" && ! -L "$SourceDir/$name" ]]; then
            tar -xOzf "$HandoffArchive" "bitrix-redis-cleanup-main/$name" > "$SourceDir/$name" \
                || error "New release file missing from upgrade archive: $name"
        fi
    done
fi
for name in "${Files[@]}"; do [[ -f "$SourceDir/$name" && ! -L "$SourceDir/$name" ]] || error "Missing/unsafe source: $name"; done
hash_file(){ local s; s=$(sha256sum -- "$1"); printf '%s' "${s%% *}"; }
# Run the new installer before planning or applying changes. It uses the local
# downloaded files and the existing destination; the parent waits and cleans up.
if [[ "$Remote" == yes && $(hash_file "$SourceDir/install.sh") != $(hash_file "$ScriptDir/install.sh") ]]; then
    bash -n "$SourceDir/install.sh"
    printf '\nNew installer detected; preparing the update with the downloaded installer (root).\n'
    BRC_INTERNAL_UPDATE_TARGET="$InstallDir" bash "$SourceDir/install.sh"
    exit 0
fi
printf '\n===== SOURCE VALIDATION =====\n'
bash -n "$SourceDir/install.sh"
"$PHPBin" -l "$SourceDir/bitrix_redis_cleanup.php"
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
[[ "$BitrixGroup" =~ ^[a-zA-Z_][a-zA-Z0-9_.-]*$ ]] || error 'Unsupported runtime group name for logrotate'
BitrixRoot=${BitrixRoot%/}
[[ "$BitrixRoot" =~ ^/[a-zA-Z0-9_./-]+$ && "$BitrixRoot" != '/' && "$(realpath -ms -- "$BitrixRoot")" == "$BitrixRoot" ]] || error 'Use a canonical absolute Bitrix root without spaces'
[[ "$InstallDir" != "$BitrixRoot" && "$InstallDir" != "$BitrixRoot/"* ]] || error 'Do not install inside the webroot'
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
# Plan any cron change before the common installation confirmation.
CronPlan=none; CronEntry=''; CronHash=''; NewCronEntry=''
if [[ -e "$CronFile" || -L "$CronFile" ]]; then
    [[ -f "$CronFile" && ! -L "$CronFile" && $(stat -c %u -- "$CronFile") == 0 && $(stat -c %h -- "$CronFile") == 1 ]] || error 'Unsafe cron file'
    CronPerm=$(stat -c %a -- "$CronFile"); (( (8#$CronPerm & 0022) == 0 )) || error 'Unsafe cron permissions'
    grep -Fxq "# install_dir=$InstallDir" "$CronFile" || error 'Existing cron belongs to another installation'
    CronHash=$(hash_file "$CronFile")
    CronEntry=$(awk -v script="$InstallDir/bitrix_redis_cleanup.php" '
        /^[[:space:]]*#/ {next}
        {for(i=7;i<=NF;i++) if($i==script){print;break}}
    ' "$CronFile")
    CronPlan=retain
    # Only migrate the exact standard children command; never rewrite a custom job.
    if [[ -n "$CronEntry" && "$CronEntry" != *$'\n'* ]]; then
        read -r cm ch cdow cmon cw command <<< "$CronEntry"
        StandardCommand="$RunUser $TimeoutBin --verbose --kill-after=15s 1920s $PHPBin $InstallDir/bitrix_redis_cleanup.php --root=$BitrixRoot --mode=children --apply --resume --limit=500000 --seconds=1800 >/dev/null"
        if [[ "$cm" =~ ^[0-9]{1,2}$ && "$ch" =~ ^[0-9]{1,2}$ && "$cdow $cmon $cw" == '* * *' && "$command" == "$StandardCommand" ]]; then
            if (( 10#$cm <= 59 && 10#$ch <= 23 )); then
                CronPlan=migrate
                NewCronEntry=${CronEntry/--mode=children/--mode=auto}
            fi
        fi
    fi
elif [[ "$ExistingInstall" == no ]]; then
    CronPlan=new
fi
printf '\n'
case "$CronPlan" in
    migrate)
        echo 'Cron: existing schedule retained; standard children job will be upgraded to auto (legacy + children) after compatibility validation.'
        echo 'Approve only if no old-format cache clients share this Redis database and SID.'
        ;;
    retain) echo 'Cron: existing configuration will be retained without changes.';;
    new) echo 'Cron: new installation; automatic cleanup will be offered after compatibility validation.';;
    none) echo 'Cron: no managed job found; automatic cleanup will remain disabled.';;
esac
# Plan logrotate separately: never overwrite a rule owned by another application.
secure_dir /etc/logrotate.d
LogrotatePlan=new; LogrotateHash=''
if [[ -e "$LogrotateFile" || -L "$LogrotateFile" ]]; then
    [[ -f "$LogrotateFile" && ! -L "$LogrotateFile" && $(stat -c %u -- "$LogrotateFile") == 0 && $(stat -c %h -- "$LogrotateFile") == 1 ]] || error 'Unsafe logrotate file'
    RuleMode=$(stat -c %a -- "$LogrotateFile"); (( (8#$RuleMode & 0022) == 0 )) || error 'Unsafe logrotate permissions'
    grep -Fxq '# Managed by bitrix-redis-cleanup/install.sh' "$LogrotateFile" || error 'Existing logrotate rule is not managed by this installer'
    grep -Fxq "# install_dir=$InstallDir" "$LogrotateFile" || error 'Existing logrotate rule belongs to another installation'
    LogrotateHash=$(hash_file "$LogrotateFile")
    LogrotatePlan=update
fi
printf 'Logrotate: %s (monthly, 12 archives, existing logs preserved).\n' "$LogrotatePlan"
# Validate the rendered rule before asking for installation approval.
LogrotatePreview=$(mktemp)
RulePreview=$(<"$SourceDir/logrotate.conf")
RulePreview=${RulePreview//@INSTALL_DIR@/$InstallDir}
RulePreview=${RulePreview//@RUNTIME_USER@/$RunUser}
RulePreview=${RulePreview//@RUNTIME_GROUP@/$BitrixGroup}
printf '%s\n' "$RulePreview" > "$LogrotatePreview"
if ! logrotate -d "$LogrotatePreview" >/dev/null 2>&1; then
    rm -f -- "$LogrotatePreview"
    error 'Invalid logrotate rule; installation not started'
fi
rm -f -- "$LogrotatePreview"
printf '\nRuntime: config.json, compatibility.json, state/, logs (existing contents preserved).\n\n'
ask 'Apply the planned installation/update?' || { echo 'Cancelled.'; exit 0; }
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
printf '\n===== LOGROTATE =====\n'
secure_dir /etc/logrotate.d
LogrotateTmp=$(mktemp /etc/logrotate.d/.bitrix-redis-cleanup.XXXXXXXX)
Rule=$(<"$SourceDir/logrotate.conf")
Rule=${Rule//@INSTALL_DIR@/$InstallDir}
Rule=${Rule//@RUNTIME_USER@/$RunUser}
Rule=${Rule//@RUNTIME_GROUP@/$BitrixGroup}
printf '%s\n' "$Rule" > "$LogrotateTmp"
chown root:root "$LogrotateTmp"; chmod 0644 "$LogrotateTmp"
logrotate -d "$LogrotateTmp" >/dev/null 2>&1 || error 'Invalid logrotate rule; not installed'
if [[ "$LogrotatePlan" == update ]]; then
    [[ -f "$LogrotateFile" && ! -L "$LogrotateFile" && $(hash_file "$LogrotateFile") == "$LogrotateHash" ]] || error 'Logrotate rule changed during installation'
else
    [[ ! -e "$LogrotateFile" && ! -L "$LogrotateFile" ]] || error 'Logrotate rule appeared during installation'
fi
mv -fT -- "$LogrotateTmp" "$LogrotateFile"; LogrotateTmp=''
echo "Logrotate configured: $LogrotateFile"
printf '\n===== AUTOMATIC CLEANUP (CRON) =====\n'
DefaultTime=02:15
write_new_cron(){
    local schedule=$1 hour minute
    [[ "$schedule" =~ ^([0-9]{1,2}):([0-9]{2})$ ]] || error 'Use HH:MM (24-hour clock)'
    hour=$((10#${BASH_REMATCH[1]})); minute=$((10#${BASH_REMATCH[2]}))
    (( minute <= 59 && hour <= 23 )) || error 'Invalid cron time'
    secure_dir /etc/cron.d
    [[ ! -e "$CronFile" && ! -L "$CronFile" ]] || error 'Cron appeared during installation; left unchanged'
    CronTmp=$(mktemp /etc/cron.d/.bitrix-redis-cleanup.XXXXXXXX)
    {
        echo '# Managed by bitrix-redis-cleanup/install.sh'
        echo "# install_dir=$InstallDir"
        echo 'SHELL=/bin/bash'
        echo 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'
        printf '%s %s * * * %s %s --verbose --kill-after=15s 1920s %s %s/bitrix_redis_cleanup.php --root=%s --mode=auto --apply --resume --limit=500000 --seconds=1800 >/dev/null\n' "$minute" "$hour" "$RunUser" "$TimeoutBin" "$PHPBin" "$InstallDir" "$BitrixRoot"
    } > "$CronTmp"
    chown root:root "$CronTmp"; chmod 0644 "$CronTmp"
    mv -nT -- "$CronTmp" "$CronFile"
    [[ ! -e "$CronTmp" ]] || error 'Cron appeared during installation; left unchanged'
    CronTmp=''
    echo "Cron configured: $CronFile (daily $schedule, server timezone, mode=auto)"
}
case "$CronPlan" in
    migrate)
        secure_dir /etc/cron.d
        [[ -f "$CronFile" && ! -L "$CronFile" && $(hash_file "$CronFile") == "$CronHash" ]] || error 'Cron changed during installation; left unchanged'
        CronTmp=$(mktemp /etc/cron.d/.bitrix-redis-cleanup.XXXXXXXX)
        awk -v old="$CronEntry" -v new="$NewCronEntry" '{if($0==old){print new; n++}else print} END{if(n!=1)exit 1}' "$CronFile" > "$CronTmp" || error 'Cannot safely migrate cron entry'
        chown root:root "$CronTmp"; chmod --reference="$CronFile" "$CronTmp"
        [[ -f "$CronFile" && ! -L "$CronFile" && $(hash_file "$CronFile") == "$CronHash" ]] || error 'Cron changed during installation; left unchanged'
        mv -fT -- "$CronTmp" "$CronFile"; CronTmp=''
        echo 'Cron upgraded: children -> auto. Existing schedule and limits retained.'
        printf '%s\n' "$NewCronEntry"
        ;;
    retain)
        echo "Existing cron retained: $CronFile"
        [[ -z "$CronEntry" ]] || printf '%s\n' "$CronEntry"
        ;;
    new)
        echo 'Current cache format: v1.1 (compatible). Automatic cleanup includes obsolete v1 indexes.'
        echo 'Enable only if no old-format cache clients share this Redis database and SID.'
        if ask 'Enable automatic daily cleanup?'; then
            read -r -p "Daily cleanup time [$DefaultTime]: " schedule; schedule=${schedule:-$DefaultTime}
            write_new_cron "$schedule"
        else echo 'Cron unchanged.'; fi
        ;;
    none) echo 'No managed cron job found. Automatic cleanup remains disabled.';;
esac
if [[ -f "$CronFile" ]] && command -v systemctl >/dev/null && ! systemctl is-active --quiet crond && ! systemctl is-active --quiet cron; then
    echo 'WARNING: cron service not active.'
fi
printf '\n===== INSTALLATION COMPLETE =====\nDiagnostic command:\nrunuser -u %s -- %s %s/bitrix_redis_cleanup.php --limit=1000 --seconds=60\n' "$RunUser" "$PHPBin" "$InstallDir"
