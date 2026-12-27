<?php
declare(strict_types=1);

// Standalone CLI; never bootstrap Bitrix or modify its configuration.
const VERSION = '1.4.0';
const CURRENT_FORMAT = 'v1.1';
const LEGACY_FORMAT = 'v1';
// Reviewed bootstrap profile. Only this profile can seed local token fingerprints.
const HASHES = [
    'Data/Cache/KeyValueEngine.php' => '3a32850fd50da862d377ecf40ce476ad930dade58d82146dbe52d290f481c365',
    'Data/CacheEngineRedis.php' => '986c48e9cd51948b0d73c2170629eb82c96dca7fb9ee331a3542a7ceba6cd088',
    'Session/Handlers/RedisSessionHandler.php' => '2fc5138a9374ac060053755e6a8fd74172ad4e3f68d45c82ace45c59096c8e5d',
];
const CHECK_LUA = <<<'LUA'
if redis.call('TYPE', KEYS[1]).ok ~= 'set' then return {0,0,0,0} end
if redis.call('PTTL', KEYS[1]) ~= -1 then return {0,0,0,1} end
local absent, live, removed = 0,0,0
for i = 2,#ARGV,2 do
  if redis.call('SISMEMBER',KEYS[1],ARGV[i]) == 1 then
    if redis.call('EXISTS',ARGV[i+1]) == 0 then
      absent = absent + 1
      if ARGV[1] == '1' then
        removed = removed + redis.call('SREM',KEYS[1],ARGV[i])
      end
    else live = live + 1 end
  end
end
return {absent,live,removed,0}
LUA;
const LEGACY_LUA = <<<'LUA'
if redis.call('TYPE', KEYS[1]).ok ~= 'set' then return {0,0} end
if redis.call('PTTL', KEYS[1]) ~= -1 then return {0,0} end
if ARGV[1] == '1' then return {1,redis.call('UNLINK',KEYS[1])} end
return {1,0}
LUA;

function insist(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
// Linux fallback for PHP installations without the optional POSIX extension.
function effectiveUid(): int {
    if (function_exists('posix_geteuid')) {
        $uid=posix_geteuid();
        insist(is_int($uid) && $uid>=0,'Cannot determine effective UID');
        return $uid;
    }
    $status=@file_get_contents('/proc/self/status');
    // Uid columns: real, effective, saved set, filesystem.
    insist(is_string($status) && preg_match('/^Uid:[ \t]+[0-9]+[ \t]+([0-9]+)[ \t]+[0-9]+[ \t]+[0-9]+[ \t]*$/m',$status,$m)===1,'Cannot determine effective UID (POSIX and /proc unavailable)');
    return (int)$m[1];
}
function globLiteral(string $s): string { return strtr($s, ['\\'=>'\\\\','*'=>'\\*','?'=>'\\?','['=>'\\[',']'=>'\\]']); }
function overlap(string $a, string $b): bool { return $a === '' || $b === '' || str_starts_with($a,$b) || str_starts_with($b,$a); }
function prefixFor(string $sid, string $key, string $mode): ?string {
    $version = $mode === 'legacy' ? LEGACY_FORMAT : CURRENT_FORMAT;
    $end = match($mode) { 'children'=>'\|IL:\|[a-f0-9]{4}', 'parents'=>'\|IL:', 'legacy'=>'\|IL:(?:\|[a-f0-9]{4})?', default=>throw new RuntimeException('Invalid mode') };
    return preg_match('~\A('.preg_quote($sid.'|'.$version.'|','~').'[a-f0-9]{40})'.$end.'\z~D',$key,$m) === 1 ? $m[1] : null;
}
function targetFor(string $prefix, mixed $decoded, string $mode): ?string {
    if (!is_string($decoded)) return null;
    if ($mode === 'parents') return preg_match('~\A[a-f0-9]{4}\z~D',$decoded) === 1 ? $prefix.'|IL:|'.$decoded : null;
    return preg_match('~\A'.preg_quote($prefix,'~').'\|/[a-f0-9]{2}/[a-f0-9]{32}\.php\z~D',$decoded) === 1 ? $decoded : null;
}
function matchFor(string $sid,string $mode): string {
    return globLiteral($sid).match($mode) {'children'=>'|'.CURRENT_FORMAT.'|*|IL:|*','parents'=>'|'.CURRENT_FORMAT.'|*|IL:','legacy'=>'|'.LEGACY_FORMAT.'|*',default=>throw new RuntimeException('Invalid mode')};
}
function localConfig(): array {
    $file=__DIR__.'/config.json';
    if (!file_exists($file) && !is_link($file)) return [];
    insist(!is_link($file) && is_readable($file) && fileowner($file)===0 && (fileperms($file)&0022)===0,'Unsafe config.json');
    $c=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    insist(is_array($c) && is_string($c['root']??null) && is_string($c['user']??null),'Invalid config.json');
    return $c;
}
function options(array $args): array {
    $o=['root'=>localConfig()['root']??'/home/bitrix/www' ,'mode'=>'children','apply'=>false,'maintenance'=>false,'resume'=>false,'reset'=>false,'limit'=>1000,'seconds'=>60,'pause-us'=>1000,'page-pause-us'=>20000,'cursor'=>null,'check'=>false];
    $seen=[];
    foreach($args as $arg) {
        if(preg_match('~^--(apply|maintenance|resume|reset|check)$~D',$arg,$m)) { $name=$m[1]; $v=true; }
        elseif(preg_match('~^--(root|mode|limit|seconds|pause-us|page-pause-us|cursor)=(.+)$~D',$arg,$m)) { $name=$m[1]; $v=$m[2]; }
        else throw new RuntimeException('Unknown option: '.$arg);
        insist(!isset($seen[$name]),'Duplicate option: '.$name); $seen[$name]=true; $o[$name]=$v;
    }
    foreach(['limit'=>[1,10000000],'seconds'=>[1,21600],'pause-us'=>[100,1000000],'page-pause-us'=>[1000,1000000]] as $k=>[$min,$max]) {
        insist(ctype_digit((string)$o[$k]) && strlen((string)$o[$k])<=8 && (int)$o[$k]>=$min && (int)$o[$k]<=$max,'Invalid --'.$k); $o[$k]=(int)$o[$k];
    }
    insist(in_array($o['mode'],['children','parents','legacy','auto'],true),'Invalid --mode');
    insist(!$o['apply'] || $o['mode']!=='parents' || $o['maintenance'],'Parents apply requires --maintenance (all cache writers stopped by operator)');
    insist($o['mode']!=='auto' || ($o['cursor']===null && $o['limit']>=2 && $o['seconds']>=2),'Auto requires separate checkpoints (no --cursor), limit and seconds >= 2');
    insist(!$o['reset'] || $o['resume'],'--reset requires --resume');
    insist($o['cursor']===null || (!$o['resume'] && preg_match('~\A[0-9]{1,20}\z~D',$o['cursor'])===1),'Invalid cursor or --resume conflict');
    insist(!$o['check'] || (!$o['apply'] && !$o['resume'] && $o['cursor']===null),'--check is read-only and cannot resume');
    return $o;
}
// Automatic maintenance uses the full shared budget, in a fixed order.
function phaseModes(string $mode): array { return $mode==='auto'?['legacy','children','parents']:[$mode]; }
function phaseApply(bool $auto,string $mode,bool $requested): bool {
    // Never delete parent references in automatic mode, even with --maintenance.
    return $requested && !($auto && $mode==='parents');
}
// The scheduler pins the approved profile and Redis process across separate invocations.
function scheduledGuard(Redis $r, array $p, string $run, array $o, array $snapshot): bool {
    $expected=getenv('BRC_RUN_ID');
    if($expected===false) return false;
    insist($expected===$run && $p['host']===getenv('BRC_SOCKET'),'Scheduled Redis target changed');
    $profile=hash('sha256',json_encode([$p,$snapshot['tokens']],JSON_THROW_ON_ERROR));
    $pinned=getenv('BRC_PROFILE');
    if($pinned!==false) insist($pinned===$profile,'Scheduled cache profile changed');
    if($o['check']) echo 'BRC_PROFILE='.$profile.PHP_EOL;
    $offline=$o['mode']==='parents' && $o['apply'];
    if($offline) {
        insist($pinned!==false && $o['maintenance'],'Missing scheduled profile');
        checkExclusiveClient($r);
    }
    return $offline;
}
function checkExclusiveClient(Redis $r): void {
    // Also detect a short-lived connection which closed between polls.
    $count=infoSection($r,'clients')['connected_clients']??null;
    $total=infoSection($r,'stats')['total_connections_received']??null;
    insist((int)$count===1 && $total!==null && (string)$total===getenv('BRC_CONNECTIONS'),
        'Unexpected Redis client during offline maintenance');
}
function persistenceBusy(array $info): bool {
    return !empty($info['rdb_bgsave_in_progress']) || !empty($info['aof_rewrite_in_progress']) || !empty($info['loading']);
}
function autoStatus(string $stop,array $finished,bool $attention): string {
    return $stop!=='completed' || $finished!==['legacy:completed','children:completed','parents:completed']
        ? 'incomplete' : ($attention?'attention':'complete');
}
function tokenFingerprint(string $source): string {
    $tokens=token_get_all($source); $normalized=[];
    // __LINE__ and __halt_compiler can make formatting significant.
    foreach($tokens as $t) if(is_array($t) && in_array($t[0],[T_LINE,T_HALT_COMPILER],true)) return hash('sha256',$source);
    foreach($tokens as $t) {
        if(is_array($t)) {
            if(in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)) continue;
            $normalized[]=[$t[0]===T_OPEN_TAG?'open':token_name($t[0]),$t[0]===T_OPEN_TAG?'<?php':$t[1]];
        } else $normalized[]=$t;
    }
    return hash('sha256',serialize($normalized));
}
// Version metadata is informational: never execute the site's PHP version file.
function parseMainVersion(string $source): string {
    $tokens=array_values(array_filter(token_get_all($source),static fn($t)=>!is_array($t)||!in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)));
    $versions=[];
    for($i=0;$i+6<count($tokens);++$i) {
        $t=$tokens[$i]; $name=$tokens[$i+2]; $value=$tokens[$i+4];
        if(!is_array($t)||$t[0]!==T_STRING||strcasecmp($t[1],'define')!==0||$tokens[$i+1]!=='('||$tokens[$i+3]!==','||$tokens[$i+5]!==')'||$tokens[$i+6]!==';') continue;
        if(!is_array($name)||$name[0]!==T_CONSTANT_ENCAPSED_STRING||!in_array($name[1],["'SM_VERSION'",'"SM_VERSION"'],true)) continue;
        if(!is_array($value)||$value[0]!==T_CONSTANT_ENCAPSED_STRING||preg_match('~\A([\'\"])([0-9]+(?:\.[0-9]+){1,3})\1\z~D',$value[1],$m)!==1) return 'unknown';
        $versions[]=$m[2];
    }
    return count($versions)===1?$versions[0]:'unknown';
}
function mainVersion(string $root): string {
    $path=$root.'/bitrix/modules/main/classes/general/version.php';
    $source=@file_get_contents($path,false,null,0,65537);
    return is_string($source)&&strlen($source)<=65536?parseMainVersion($source):'unknown';
}
function sourceSnapshot(string $root): array {
    $raw=[]; $tokens=[]; $version=null;
    $files=array_merge(array_keys(HASHES),['Data/RedisConnection.php','Data/Configurator/RedisConnectionConfigurator.php']);
    foreach($files as $file) {
        $p=$root.'/bitrix/modules/main/lib/'.$file;
        insist(is_readable($p),'Missing source: '.$file);
        $src=file_get_contents($p); insist(is_string($src),'Cannot read source: '.$file);
        $raw[$file]=hash('sha256',$src); $tokens[$file]=tokenFingerprint($src);
        if($file==='Data/Cache/KeyValueEngine.php') {
            $code=''; foreach(token_get_all($src) as $t) if(!is_array($t)||!in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true)) $code.=is_array($t)?$t[1]:$t;
            if(preg_match_all('~\$this->sid\.=[\'"]\|(v[0-9]+(?:\.[0-9]+)*)[\'"];~',$code,$m)===1) $version=$m[1][0];
        }
    }
    return ['raw'=>$raw,'tokens'=>$tokens,'format'=>$version];
}
function sourceUnchanged(string $root,array $snapshot): bool {
    foreach($snapshot['raw'] as $file=>$hash) {
        $p=$root.'/bitrix/modules/main/lib/'.$file;
        if(!is_readable($p)||hash_file('sha256',$p)!==$hash) return false;
    }
    return true;
}
function reviewedRaw(array $snapshot): bool {
    foreach(HASHES as $file=>$hash) if(($snapshot['raw'][$file]??null)!==$hash) return false;
    return true;
}
function compatibility(string $root,array $snapshot): bool {
    $f=__DIR__.'/compatibility.json';
    if(!is_file($f)||is_link($f)||fileowner($f)!==0||(fileperms($f)&0022)!==0) return false;
    $v=json_decode((string)file_get_contents($f),true);
    return is_array($v) && ($v['schema']??null)===1 && ($v['root']??null)===$root
        && ($v['format']??null)===CURRENT_FORMAT && $snapshot['format']===CURRENT_FORMAT
        && ($v['tokens']??null)===$snapshot['tokens'];
}
function prepareProfile(string $root): int {
    insist(effectiveUid()===0,'Profile enrollment requires root');
    $root=realpath($root); insist(is_string($root),'Invalid Bitrix root');
    $snapshot=sourceSnapshot($root); $file=__DIR__.'/compatibility.json';
    if(compatibility($root,$snapshot)){echo "Compatibility profile retained.\n";return 0;}
    if(file_exists($file)||is_link($file)){echo "Compatibility profile differs; deletion remains disabled.\n";return 2;}
    if(!reviewedRaw($snapshot)||$snapshot['format']!==CURRENT_FORMAT){echo "Unreviewed source profile; diagnostics only.\n";return 2;}
    $tmp=tempnam(__DIR__,'.profile-'); insist(is_string($tmp),'Cannot stage profile');
    try {
        $data=json_encode(['schema'=>1,'root'=>$root,'format'=>CURRENT_FORMAT,'tokens'=>$snapshot['tokens']],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
        insist(file_put_contents($tmp,$data)===strlen($data) && chmod($tmp,0644),'Cannot write profile');
        // Never overwrite an existing approval, including an unexpected link.
        insist(link($tmp,$file),'Cannot publish profile');
    } finally {unlink($tmp);}
    echo "Compatibility profile initialized from reviewed source.\n";return 0;
}
function configCheck(string $root): array {
    foreach(['/bitrix/.settings_extra.php','/local/.settings.php','/local/.settings_extra.php'] as $extra) insist(!file_exists($root.$extra) && !is_link($root.$extra),'Additional settings detected; review required: '.$extra);
    $f=$root.'/bitrix/.settings.php'; insist(is_readable($f),'Missing .settings.php');
    $s=(static function($file){return require $file;})($f);
    $c=$s['cache']['value']??[]; $r=$c['redis']??[]; $session=$s['session']['value']['handlers']['general']??[];
    $sid=$c['sid']??null; $host=$r['host']??null; $sp=$session['keyPrefix']??'BX';
    insist(is_string($sid) && strlen($sid)>0 && strlen($sid)<=512 && !str_contains($sid,'|') && !preg_match('/[\x00-\x1f\x7f]/',$sid),'Unsupported cache SID');
    insist(is_string($host) && $host!=='' && !preg_match('/[\x00-\x20\x7f]/',$host),'Invalid Redis host');
    $port=integerSetting($r['port']??(str_starts_with($host,'/')?0:6379),0,65535,'port');
    insist(str_starts_with($host,'/') ? $port===0 : ($port>0 && preg_match('/\A[a-zA-Z0-9.:-]+\z/D',$host)===1),'Unsupported Redis endpoint');
    $db=integerSetting($r['dbindex']??0,0,65535,'dbindex');
    insist(($c['type']??null)==='redis' && empty($c['full_clean']) && empty($r['servers']) && empty($c['servers']) && empty($r['prefix']) && empty($c['class_name']) && empty($c['className']),'Unsupported cache profile');
    insist(($session['type']??null)==='redis' && is_string($sp) && !overlap($sp,$sid.'|'.LEGACY_FORMAT.'|') && !overlap($sp,$sid.'|'.CURRENT_FORMAT.'|'),'Unsupported or overlapping session profile');
    foreach([$c,$r,$session] as $entry) foreach(['password','auth','username','user','servers','cluster','tls','context'] as $k) insist(empty($entry[$k]),'Unsupported Redis option: '.$k);
    insist(!isset($s['connections']['value']['cache.redis']),'Explicit cache.redis connection requires review');
    $serializer=$c['serializer']??$r['serializer']??(defined('Redis::SERIALIZER_IGBINARY')?Redis::SERIALIZER_IGBINARY:Redis::SERIALIZER_PHP);
    $compression=$c['compression']??$r['compression']??(defined('Redis::COMPRESSION_LZ4')?Redis::COMPRESSION_LZ4:Redis::COMPRESSION_NONE);
    $serializer=integerSetting($serializer,0,255,'serializer'); $compression=integerSetting($compression,0,255,'compression');
    $level=integerSetting($c['compression_level']??$r['compression_level']??0,-100,100,'compression_level');
    return ['sid'=>$sid,'host'=>$host,'port'=>$port,'db'=>$db,'session_prefix'=>$sp,'serializer'=>$serializer,'compression'=>$compression,'compression_level'=>$level,'settings_hash'=>hash_file('sha256',$f)];
}
function integerSetting(mixed $v,int $min,int $max,string $name): int {
    insist((is_int($v)||(is_string($v)&&preg_match('/\A-?[0-9]{1,6}\z/D',$v)===1)) && (int)$v>=$min && (int)$v<=$max,'Invalid Redis '.$name);
    return (int)$v;
}
function infoSection(Redis $r,string $name): array { $i=$r->info($name); insist(is_array($i),'INFO '.$name.' failed'); return $i; }
function connectProfile(array $p): Redis {
    insist(extension_loaded('redis'),'Missing PHP Redis extension');
    foreach(['connect','select','setOption','getOption','rawCommand','info','_pack','_unpack','type','pttl'] as $method) insist(method_exists('Redis',$method),'Missing phpredis method: '.$method);
    $r=new Redis(); insist($r->connect($p['host'],$p['port'],3.0,null,0,3.0),'Redis connect failed');
    insist($r->select($p['db']),'Cannot select Redis database');
    insist($r->setOption(Redis::OPT_SERIALIZER,Redis::SERIALIZER_NONE) && $r->setOption(Redis::OPT_COMPRESSION,Redis::COMPRESSION_NONE),'Cannot set raw connection options');
    insist((infoSection($r,'replication')['role']??null)==='master','Redis is not primary');
    $cluster=infoSection($r,'cluster')['cluster_enabled']??null; insist($cluster===0 || $cluster==='0','Redis cluster is unsupported or status unknown');
    $commands=['SCAN','SSCAN','TYPE','PTTL','SCARD','SISMEMBER','EXISTS','SREM','UNLINK','EVAL'];
    $cap=$r->rawCommand('COMMAND','INFO',...$commands);
    insist(is_array($cap)&&count($cap)===count($commands),'Cannot verify Redis capabilities');
    foreach($cap as $entry) insist(is_array($entry)&&count($entry)>0,'Redis command unavailable');
    return $r;
}
function decoder(array $p): Redis {
    $d=new Redis();
    insist($d->setOption(Redis::OPT_SERIALIZER,$p['serializer']) && $d->getOption(Redis::OPT_SERIALIZER)===$p['serializer'],'Unsupported serializer');
    insist($d->setOption(Redis::OPT_COMPRESSION,$p['compression']) && $d->getOption(Redis::OPT_COMPRESSION)===$p['compression'],'Unsupported compression');
    if($p['compression']!==Redis::COMPRESSION_NONE) insist($d->setOption(Redis::OPT_COMPRESSION_LEVEL,$p['compression_level']),'Unsupported compression level');
    $probe='bitrix-redis-cleanup: binary decoder test'; insist($d->_unpack($d->_pack($probe))===$probe,'Decoder round-trip failed'); return $d;
}
function previousIdentity(string $root,array $p,string $run,string $mode,bool $apply,array $snapshot): ?string {
    // Migrate a 1.0.0 checkpoint only for the exact old profile and Redis process.
    if(!defined('Redis::COMPRESSION_LZ4')||!reviewedRaw($snapshot)||$p['port']!==0||$p['db']!==0||$p['serializer']!==2||$p['compression']!==Redis::COMPRESSION_LZ4||$p['compression_level']!==0) return null;
    $old=['sid'=>$p['sid'],'socket'=>$p['host'],'session_prefix'=>$p['session_prefix'],'settings_hash'=>$p['settings_hash']];
    return hash('sha256',json_encode(['1.0.0',HASHES,$root,$old,$run,$mode,$apply],JSON_THROW_ON_ERROR));
}
function stateRead(string $file,string $identity,bool $reset,?string $previous=null): string {
    if ($reset || !is_file($file)) return '0';
    $v=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    insist(is_array($v) && isset($v['identity'],$v['cursor']) && is_string($v['cursor']) && preg_match('~\A[0-9]{1,20}\z~D',$v['cursor'])===1,'Invalid checkpoint; use --resume --reset');
    return ($v['identity']===$identity || ($previous!==null && $v['identity']===$previous)) ? $v['cursor'] : '0';
}
function stateWrite(string $file,string $identity,string $cursor): void {
    $tmp=tempnam(dirname($file),'.checkpoint-'); insist(is_string($tmp),'Cannot stage checkpoint');
    try { $data=json_encode(['identity'=>$identity,'cursor'=>$cursor,'updated'=>date('c')],JSON_THROW_ON_ERROR).PHP_EOL; insist(file_put_contents($tmp,$data)===strlen($data),'Cannot write checkpoint'); insist(rename($tmp,$file),'Cannot publish checkpoint'); } finally { if(is_file($tmp)) unlink($tmp); }
}
// Human-readable log fields; raw JSON counters and byte/second fields remain unchanged.
function fmtCount(int $n): string { return number_format($n,0,'.',' '); }
function fmtDuration(float $seconds): string {
    $cs=(int)round(max(0.0,$seconds)*100);
    return sprintf('%02d:%02d:%02d.%02d',intdiv($cs,360000),intdiv($cs,6000)%60,intdiv($cs,100)%60,$cs%100);
}
function fmtBytes(mixed $bytes,bool $signed=false): string {
    if(!is_numeric($bytes)) return 'unknown';
    $n=(float)$bytes; $v=abs($n); $units=['B','KiB','MiB','GiB','TiB']; $i=0;
    while($v>=1024 && $i<count($units)-1){$v/=1024;++$i;}
    $sign=$n<0?'-':($signed && $n>0?'+':'');
    return $sign.number_format($v,$i===0?0:2,'.',' ').' '.$units[$i];
}
function fmtStats(array $stats): string {
    $fields=[];
    foreach($stats as $name=>$value) $fields[]=$name.'='.fmtCount($value);
    return implode('; ',$fields);
}
// Optional operating-system metrics. Missing SWAP/ZRAM is normal, never a cleanup error.
function parseProcMetrics(string $text, bool $kilobytes): array {
    $result=[];
    foreach(explode("\n",$text) as $line) {
        if(preg_match('/^([A-Za-z_][A-Za-z_0-9]*):?\s+(\d+)(?:\s+kB)?\s*$/D',$line,$m)===1)
            $result[$m[1]]=(int)$m[2]*($kilobytes?1024:1);
    }
    return $result;
}
function systemMetrics(?string $memText=null, ?string $vmText=null, ?array $zramDevices=null): array {
    $m=parseProcMetrics($memText??((string)(@file_get_contents('/proc/meminfo')?:'')),true);
    $v=parseProcMetrics($vmText??((string)(@file_get_contents('/proc/vmstat')?:'')),false);
    $swapTotal=$m['SwapTotal']??null; $swapFree=$m['SwapFree']??null;
    $out=[
        'ram_total'=>$m['MemTotal']??'N/A',
        'ram_available'=>$m['MemAvailable']??'N/A',
        'swap_total'=>$swapTotal??'N/A',
        'swap_used'=>is_int($swapTotal)&&is_int($swapFree)?max(0,$swapTotal-$swapFree):'N/A',
        'pswpin'=>$v['pswpin']??'N/A', 'pswpout'=>$v['pswpout']??'N/A',
        'zram_enabled'=>0, 'zram_data'=>0, 'zram_compressed'=>0, 'zram_memory'=>0
    ];
    $devices=$zramDevices??glob('/sys/block/zram[0-9]*',GLOB_ONLYDIR);
    if($devices===false) { $out['zram_enabled']='N/A'; foreach(['zram_data','zram_compressed','zram_memory'] as $k)$out[$k]='N/A'; return $out; }
    foreach($devices as $dev) {
        if(!is_string($dev))continue;
        $size=@file_get_contents($dev.'/disksize');
        if(!is_string($size)||!ctype_digit(trim($size))||((int)trim($size))<=0) continue;
        $out['zram_enabled']=1;
        $mm=@file_get_contents($dev.'/mm_stat');
        $parts=is_string($mm)?preg_split('/\s+/',trim($mm)):[];
        if(!is_array($parts) || count($parts)<3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !ctype_digit($parts[2])) {
            foreach(['zram_data','zram_compressed','zram_memory'] as $k)$out[$k]='N/A';
            continue;
        }
        foreach(['zram_data','zram_compressed','zram_memory'] as $i=>$key)
            if(is_int($out[$key]))$out[$key]+=(int)$parts[$i];
    }
    return $out;
}
function autoMetrics(Redis $redis, int $db): string {
    $out=['redis_keys'=>'N/A','redis_expires'=>'N/A','redis_memory'=>'N/A','lazyfree_pending'=>'N/A'];
    try {
        $info=$redis->info('keyspace');
        if(is_array($info)) {
            $dbinfo=$info['db'.$db]??null;
            if($dbinfo===null){$out['redis_keys']=0;$out['redis_expires']=0;}
            elseif(is_array($dbinfo)) {
                if(isset($dbinfo['keys'])&&is_numeric($dbinfo['keys']))$out['redis_keys']=(int)$dbinfo['keys'];
                if(isset($dbinfo['expires'])&&is_numeric($dbinfo['expires']))$out['redis_expires']=(int)$dbinfo['expires'];
            } elseif(is_string($dbinfo)) {
                foreach(['keys'=>'redis_keys','expires'=>'redis_expires'] as $field=>$output)
                    if(preg_match('/(?:^|,)'.preg_quote($field,'/').'=(\d+)(?:,|$)/',$dbinfo,$match)===1)$out[$output]=(int)$match[1];
            }
        }
    } catch(Throwable) { /* Statistics must not interrupt cleanup. */ }
    try {
        $info=$redis->info('memory');
        if(is_array($info)) {
            if(isset($info['used_memory'])&&is_numeric($info['used_memory']))$out['redis_memory']=(int)$info['used_memory'];
            if(isset($info['lazyfree_pending_objects'])&&is_numeric($info['lazyfree_pending_objects']))$out['lazyfree_pending']=(int)$info['lazyfree_pending_objects'];
        }
    } catch(Throwable) { /* Statistics must not interrupt cleanup. */ }
    try { $out+=systemMetrics(); } catch(Throwable) { /* Logging is best effort. */ }
    return implode(' ',array_map(static fn($key,$value)=>$key.'='.$value,array_keys($out),array_values($out)));
}
function logLine(string $msg,bool $error=false): void {
    $line=date('c').' '.$msg.PHP_EOL;
    $file=__DIR__.'/bitrix_redis_cleanup.log';
    // Open for each line; system logrotate renames the file and creates a new one.
    if(is_file($file) && !is_link($file)) {
        $fp=@fopen($file,'a');
        if($fp!==false) {
            try {
                if(flock($fp,LOCK_EX)) {
                    if(fwrite($fp,$line)!==strlen($line)) fwrite(STDERR,"WARNING: log write incomplete\n");
                    fflush($fp);
                } else fwrite(STDERR,"WARNING: log lock failed\n");
            } finally { fclose($fp); }
        } else fwrite(STDERR,"WARNING: cannot open log file\n");
    }
    fwrite($error?STDERR:STDOUT,$line);
}
function selfTest(): void {
    $sid='/home/bitrix/www#022'; $p=$sid.'|v1.1|'.str_repeat('a',40); $v1=$sid.'|v1|'.str_repeat('a',40);
    insist(prefixFor($sid,$p.'|IL:|c0ea','children')===$p,'child');
    insist(prefixFor($sid,$p.'|IL:','parents')===$p,'parent');
    insist(prefixFor($sid,$v1.'|IL:','legacy')===$v1 && prefixFor($sid,$v1.'|IL:|c0ea','legacy')===$v1,'legacy');
    foreach([$p.'|IL:', $p.'|BL:|c0ea', $v1.'|IL:|c0ea','PHPSESSID:abc',$p.'|IL:|c0ea|x'] as $bad) insist(prefixFor($sid,$bad,'children')===null,'child exclusion');
    foreach([$p.'|IL:',$p.'|IL:|c0ea',$v1.'|BL:',$v1.'|BL:|c0ea',$v1.'|needClean',$v1.'|/ab/'.str_repeat('b',32).'.php',$v1.'|IL:|c0ea|x','other'.$v1.'|IL:','PHPSESSID:abc'] as $bad) insist(prefixFor($sid,$bad,'legacy')===null,'legacy exclusion');
    $ref=$p.'|/ab/'.str_repeat('b',32).'.php'; insist(targetFor($p,$ref,'children')===$ref,'reference');
    foreach(['PHPSESSID:abc',$ref.'|old',$v1.'|/ab/'.str_repeat('b',32).'.php',null] as $bad) insist(targetFor($p,$bad,'children')===null,'reference exclusion');
    insist(targetFor($p,'c0ea','parents')===$p.'|IL:|c0ea' && targetFor($p,'bad','parents')===null,'parent reference');
    insist(!overlap('PHPSESSID:',$sid.'|v1.1|') && overlap($sid,$sid.'|v1.1|'),'session separation');
    insist(globLiteral('a[*]?\\')==='a\\[\\*\\]\\?\\\\','glob escape');
    insist(options([])['apply']===false,'dry-run default');
    insist(options(['--mode=legacy','--apply'])['apply']===true,'online legacy apply');
    insist(options(['--mode=auto','--apply','--resume'])['mode']==='auto','combined mode');
    insist(phaseModes('auto')===['legacy','children','parents'] && phaseModes('parents')===['parents'],'phase order');
    insist(phaseApply(true,'legacy',true) && phaseApply(true,'children',true) && !phaseApply(true,'parents',true),'automatic parents read-only');
    insist(!phaseApply(true,'legacy',false) && !phaseApply(true,'children',false) && !phaseApply(true,'parents',false) && phaseApply(false,'parents',true),'manual and diagnostic modes');
    insist(!persistenceBusy(['rdb_bgsave_in_progress'=>0,'aof_rewrite_in_progress'=>'0','loading'=>0]) && persistenceBusy(['rdb_bgsave_in_progress'=>1]) && persistenceBusy(['aof_rewrite_in_progress'=>1]) && persistenceBusy(['loading'=>1]),'persistence check');
    $done=['legacy:completed','children:completed','parents:completed'];
    insist(autoStatus('completed',$done,false)==='complete' && autoStatus('completed',$done,true)==='attention' && autoStatus('time limit',[],false)==='incomplete' && autoStatus('completed',array_slice($done,0,2),false)==='incomplete','automatic result');
    foreach([['--mode=parents','--apply'],['--mode=auto','--cursor=0'],['--mode=auto','--limit=1'],['--mode=auto','--seconds=1'],['--resume','--cursor=0'],['--limit=0'],['--apply','--check']] as $bad) { $rejected=false; try{options($bad);}catch(RuntimeException){$rejected=true;} insist($rejected,'unsafe args accepted'); }
    $tmp=tempnam(sys_get_temp_dir(),'brc-'); insist(is_string($tmp),'test temp file'); unlink($tmp);
    try{stateWrite($tmp,'a','42'); insist(stateRead($tmp,'a',false)==='42' && stateRead($tmp,'b',false)==='0' && stateRead($tmp,'a',true)==='0','checkpoint');}finally{if(is_file($tmp)) unlink($tmp);}
    insist(fmtCount(180740)==='180 740' && fmtCount(0)==='0','count format');
    insist(fmtDuration(600.13)==='00:10:00.13' && fmtDuration(59.999)==='00:01:00.00' && fmtDuration(3661.25)==='01:01:01.25','duration format');
    insist(fmtBytes(60474496)==='57.67 MiB' && fmtBytes(-60474496,true)==='-57.67 MiB' && fmtBytes(1024,true)==='+1.00 KiB' && fmtBytes(null)==='unknown','memory format');
    insist(fmtStats(['indexes'=>180740,'invalid'=>0])==='indexes=180 740; invalid=0','stats format');
    insist(tokenFingerprint('<?php $a = 1; // comment')===tokenFingerprint('<?php $a=1;'),'comment/whitespace compatibility');
    insist(tokenFingerprint('<?php $a=1;')!==tokenFingerprint('<?php $a=2;'),'semantic change detection');
    insist(parseMainVersion('<?php define("SM_VERSION", "26.1100.0"); define("SM_VERSION_DATE", "2026-10-09 11:01:03");')==='26.1100.0','main version');
    insist(parseMainVersion("<?php /* define('SM_VERSION','1.2.3'); */ define ( 'SM_VERSION', '26.1100.1' );")==='26.1100.1','main version comments');
    insist(parseMainVersion('<?php define("SM_VERSION", getenv("VERSION"));')==='unknown','dynamic version');
    insist(parseMainVersion('<?php define("SM_VERSION", "26.1100.0"); define("SM_VERSION", "26.1100.1");')==='unknown','ambiguous version');
    insist(parseMainVersion('<?php // missing version')==='unknown','missing version');
    insist(stateReadTestMigration(),'checkpoint migration');
    $metrics=systemMetrics("MemTotal: 10240 kB\nMemAvailable: 2048 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n", "pswpin 12\npswpout 24\n", []);
    insist($metrics['ram_total']===10485760 && $metrics['ram_available']===2097152 && $metrics['swap_total']===0 && $metrics['swap_used']===0,'memory metrics');
    insist($metrics['zram_enabled']===0 && $metrics['zram_memory']===0 && $metrics['pswpin']===12 && $metrics['pswpout']===24,'optional swap/zram metrics');
    $zramFixture=sys_get_temp_dir().'/brc-zram-'.bin2hex(random_bytes(6));
    insist(mkdir($zramFixture,0700),'zram fixture');
    try {
        file_put_contents($zramFixture.'/disksize','8388608');
        file_put_contents($zramFixture.'/mm_stat','4096000 1024000 1100000 0 0 0 0 0');
        $withSwap=systemMetrics("SwapTotal: 2048 kB\nSwapFree: 512 kB\n",'',[$zramFixture]);
        insist($withSwap['swap_used']===1572864 && $withSwap['zram_enabled']===1 && $withSwap['zram_memory']===1100000 && $withSwap['zram_compressed']===1024000 && $withSwap['zram_data']===4096000,'zram metrics');
    } finally { @unlink($zramFixture.'/disksize'); @unlink($zramFixture.'/mm_stat'); @rmdir($zramFixture); }
    $unknown=systemMetrics('', '', []);
    insist($unknown['swap_used']==='N/A' && $unknown['zram_enabled']===0,'missing metric handling');
    echo "Self-test OK (filters, options, phase order, parent safety, auto status, persistence, checkpoints, compatibility fingerprints, version metadata, formatting, system metrics; no Redis connection)\n";
}
function stateReadTestMigration(): bool {
    $f=tempnam(sys_get_temp_dir(),'brc-'); if($f===false)return false;
    try{stateWrite($f,'old','123');return stateRead($f,'new',false,'old')==='123' && stateRead($f,'new',false,'wrong')==='0';}finally{unlink($f);}
}
function help(): void {
    echo <<<'HELP'
bitrix-redis-cleanup 1.4.0
php bitrix_redis_cleanup.php [--root=/home/bitrix/www] [--mode=children|parents|legacy|auto]
  [--apply] [--maintenance] [--limit=1000] [--seconds=60]
  [--resume [--reset] | --cursor=0] [--pause-us=1000] [--page-pause-us=20000]
  --check       Validate source/config/connection/decoder only (exit 2 if not approved)
  --self-test   Local unit checks, no Redis
  --help        This help
Default: dry-run, child indexes only. Parents apply requires offline maintenance.
Legacy apply: only known v1 indexes; verify no old-format cache clients remain.
Auto: full legacy, then children, then read-only parents within the shared budget.
      Stops before later phases if a phase is incomplete; persistence wait up to 300s.
      Exit 3: incomplete auto run or completed scan requiring review.
Resume checkpoints are separate by mode and dry-run/apply. Limits checked at page boundaries.
HELP;
    echo PHP_EOL;
}
function main(array $args): int {
    if(count($args)===1 && str_starts_with($args[0],'--prepare-profile=')) return prepareProfile(substr($args[0],18));
    if($args===['--help']) {help(); return 0;}
    if($args===['--self-test']) {selfTest();return 0;}
    $o=options($args); $start=microtime(true); $lock=null; $r=null; $s=null;
    try {
        insist(effectiveUid()!==0,'Run as configured unprivileged user, not root');
        insist(is_writable(__DIR__.'/bitrix_redis_cleanup.log'),'Log file not writable; run installer');
        $lock=fopen(__DIR__.'/state/cleanup.lock','c'); insist(is_resource($lock) && flock($lock,LOCK_EX|LOCK_NB),'Another run is active or lock unavailable');
        $root=realpath($o['root']); insist(is_string($root),'Invalid Bitrix root');
        insist(extension_loaded('redis'),'Missing PHP Redis extension');
        $snapshot=sourceSnapshot($root); $approved=compatibility($root,$snapshot); $mainVersion=mainVersion($root);
        if(!$approved) {logLine('WARNING: source not approved; known-format diagnostics only',true); insist(!$o['apply'],'Deletion blocked until source compatibility is reviewed');}
        $p=configCheck($root); $r=connectProfile($p); $d=decoder($p);
        $run=infoSection($r,'server')['run_id']??null; insist(is_string($run) && $run!=='','Redis run_id unavailable');
        $offline=scheduledGuard($r,$p,$run,$o,$snapshot);
        if($o['check']) {logLine('CHECK '.($approved?'OK':'DIAGNOSTICS ONLY').' version='.VERSION.' main_version='.$mainVersion.' format='.($snapshot['format']??'unknown').' sid='.$p['sid'].' session_prefix='.$p['session_prefix'].' db='.$p['db'].' serializer='.$p['serializer'].' compression='.$p['compression'].' redis='.(infoSection($r,'server')['redis_version']??'unknown').' phpredis='.phpversion('redis').' run_id='.$run);return $approved?0:2;}
        $auto=$o['mode']==='auto';
        $modes=phaseModes($o['mode']);
        $deadline=$start+$o['seconds']; $totalIndexes=0; $finished=[]; $overallStop='completed';
        $attention=false; $persistenceWait=0.0; $waitBudget=300.0;
        if($auto) logLine('AUTO START version='.VERSION.' main_version='.$mainVersion.' '.($o['apply']?'APPLY':'DRY-RUN').' total_limit='.fmtCount($o['limit']).' ; total_seconds='.$o['seconds'].' ; phases=legacy,children,parents ; parents=DRY-RUN ; persistence_wait_budget=300');
        if($auto) logLine('AUTO STATS BEFORE '.autoMetrics($r,$p['db']));
        $report=[];
        foreach($modes as $mode) {
            $s=null;
            $phaseStart=$auto?microtime(true):$start;
            $phaseLimit=$o['limit']-$totalIndexes;
            if($phaseLimit<=0){$overallStop='index limit';break;}
            if($phaseStart>=$deadline){$overallStop='time limit';break;}
            $phaseDeadline=$deadline;
            $apply=phaseApply($auto,$mode,$o['apply']); $sid=$p['sid'];
            $id=hash('sha256',json_encode(['scan-schema-1',$snapshot['tokens'],$root,$p,$run,$mode,$apply],JSON_THROW_ON_ERROR));
            $file=__DIR__.'/state/'.$mode.'-'.($apply?'apply':'dry').'.json';
            $cursor=$o['resume']?stateRead($file,$id,$o['reset'],$approved?previousIdentity($root,$p,$run,$mode,$apply,$snapshot):null):($o['cursor']??'0'); $initial=$cursor;
            $s=['indexes'=>0,'members'=>0,'absent'=>0,'live'=>0,'removed'=>0,'invalid'=>0,'large_skipped'=>0,'other_skipped'=>0,'pages'=>0,'legacy_candidates'=>0,'legacy_unlinked'=>0];
            $before=infoSection($r,'memory')['used_memory']??null;
            logLine('START version='.VERSION.' main_version='.$mainVersion.' mode='.$mode.' '.($apply?'APPLY':'DRY-RUN').' cursor='.$cursor.' run_id='.$run.' used_memory_before='.$before.' ('.fmtBytes($before).')');
            $stop='completed'; $lastCheckpoint=microtime(true); $lastProgress=$lastCheckpoint;
            do {
                if(microtime(true)>=$phaseDeadline){$stop='time limit';break;}
                // Fail closed on a changed source/config. No automatic approval of new hashes.
                if($s['pages']%10===0) {
                    insist(sourceUnchanged($root,$snapshot) && (!$apply || compatibility($root,$snapshot)),'Source changed during run'); insist(configCheck($root)===$p,'Settings changed during run');
                    insist((infoSection($r,'server')['run_id']??null)===$run,'Redis restarted during run');
                    $persist=infoSection($r,'persistence');
                    if(persistenceBusy($persist)) {
                        if(!$auto && !$offline){$stop='persistence busy';break;}
                        $waitStart=microtime(true);
                        $waitDeadline=min($phaseDeadline,$waitStart+max(0.0,$waitBudget-$persistenceWait));
                        logLine('WAIT mode='.$mode.' reason=persistence busy ; cursor='.$cursor);
                        while(persistenceBusy($persist) && microtime(true)<$waitDeadline) {
                            $sleep=min(5.0,max(0.0,$waitDeadline-microtime(true)));
                            if($sleep<=0.0)break;
                            usleep((int)ceil($sleep*1000000));
                            insist((infoSection($r,'server')['run_id']??null)===$run,'Redis restarted during persistence wait');
                            $persist=infoSection($r,'persistence');
                        }
                        $persistenceWait+=microtime(true)-$waitStart;
                        if(persistenceBusy($persist)){$stop='persistence busy';break;}
                        logLine('WAIT END mode='.$mode.' ; total_wait_sec='.number_format($persistenceWait,2,'.',''));
                        // Revalidate all guards before processing the first page after the wait.
                        insist(sourceUnchanged($root,$snapshot) && (!$apply || compatibility($root,$snapshot)),'Source changed during persistence wait');
                        insist(configCheck($root)===$p,'Settings changed during persistence wait');
                        insist((infoSection($r,'server')['run_id']??null)===$run,'Redis restarted during persistence wait');
                        if(microtime(true)>=$phaseDeadline){$stop='time limit';break;}
                    }
                }
                if($offline) checkExclusiveClient($r);
                $page=$r->rawCommand('SCAN',$cursor,'MATCH',matchFor($sid,$mode),'COUNT','100');
                insist(is_array($page) && count($page)===2 && is_array($page[1]),'SCAN failed');
                foreach($page[1] as $key) {
                    $prefix=prefixFor($sid,$key,$mode);
                    if($prefix===null){++$s['other_skipped'];continue;}
                    ++$s['indexes'];
                    if($mode==='legacy') {
                        $ret=$r->rawCommand('EVAL',LEGACY_LUA,1,$key,$apply?'1':'0');
                        insist(is_array($ret)&&count($ret)===2,'Legacy check failed');
                        $s['legacy_candidates']+=(int)$ret[0];$s['legacy_unlinked']+=(int)$ret[1];if(!$ret[0])++$s['other_skipped'];
                        usleep($o['pause-us']);continue;
                    }
                    if($r->type($key)!==Redis::REDIS_SET || $r->pttl($key)!==-1){++$s['other_skipped'];continue;}
                    $card=$r->rawCommand('SCARD',$key);insist(is_int($card),'SCARD failed');
                    if($card>1000){++$s['large_skipped'];continue;}
                    // Collect a bounded snapshot before mutating; do not mutate during SSCAN.
                    $inner='0';$rounds=0;$all=[];$skip=false;
                    do {
                        $m=$r->rawCommand('SSCAN',$key,$inner,'COUNT','64');
                        insist(is_array($m)&&count($m)===2&&is_array($m[1]),'SSCAN failed');$inner=(string)$m[0];
                        foreach($m[1] as $raw){$all[$raw]=$raw;if(count($all)>1000){$skip=true;break;}}
                        if($skip || (++$rounds>=32 && $inner!=='0')){$skip=true;break;}
                    }while($inner!=='0');
                    if($skip){++$s['large_skipped'];continue;}
                    $pairs=[];
                    foreach($all as $raw){
                        ++$s['members'];try{$decoded=@$d->_unpack($raw);}catch(Throwable){$decoded=null;}
                        $target=targetFor($prefix,$decoded,$mode);
                        if($target===null){++$s['invalid'];if($apply)throw new RuntimeException('Unexpected member encoding/format; stopped before modifying this index');continue;}
                        $pairs[]=[$raw,$target];
                    }
                    foreach(array_chunk($pairs,32) as $chunk){
                        $argv=[$apply?'1':'0'];foreach($chunk as [$raw,$target]){$argv[]=$raw;$argv[]=$target;}
                        $ret=$r->rawCommand('EVAL',CHECK_LUA,1,$key,...$argv);insist(is_array($ret)&&count($ret)===4,'Lua check failed');
                        $s['absent']+=(int)$ret[0];$s['live']+=(int)$ret[1];$s['removed']+=(int)$ret[2];$s['other_skipped']+=(int)$ret[3];
                        usleep($o['pause-us']);
                    }
                    usleep($o['pause-us']);
                }
                $cursor=(string)$page[0];++$s['pages'];
                if($o['resume'] && (microtime(true)-$lastCheckpoint>=5 || $cursor==='0')){stateWrite($file,$id,$cursor);$lastCheckpoint=microtime(true);}
                if(microtime(true)-$lastProgress>=300){logLine('PROGRESS '.fmtStats($s).' ; duration='.fmtDuration(microtime(true)-$phaseStart).' ; cursor='.$cursor);$lastProgress=microtime(true);}
                if($cursor==='0')break;
                if($s['indexes']>=$phaseLimit){$stop='index limit';break;}
                if(microtime(true)>=$phaseDeadline){$stop='time limit';break;}
                usleep($o['page-pause-us']);
            }while(true);
            if($o['resume'])stateWrite($file,$id,$cursor);
            $after=infoSection($r,'memory')['used_memory']??null;
            $elapsed=microtime(true)-$phaseStart;
            $delta=is_numeric($before)&&is_numeric($after)?$after-$before:null;
            logLine('SUMMARY '.fmtStats($s));
            logLine(json_encode($s,JSON_THROW_ON_ERROR));
            logLine('END stop='.$stop.' elapsed_sec='.number_format($elapsed,2,'.','').' next_cursor='.$cursor.' initial_cursor='.$initial.' run_id='.$run.' used_memory_after='.$after.' memory_delta_bytes='.($delta??'unknown').' | duration='.fmtDuration($elapsed).' ; memory='.fmtBytes($before).' -> '.fmtBytes($after).' ; delta='.fmtBytes($delta,true));
            $report[$mode]=['apply'=>$apply,'stop'=>$stop,'cursor'=>$cursor,'stats'=>$s];
            $totalIndexes+=$s['indexes']; $finished[]=$mode.':'.$stop;
            $overallStop=$stop;
            if($s['invalid']>0 || $s['large_skipped']>0)$attention=true;
            // Do not move to a later phase until this cursor has reached zero.
            if($auto && $stop!=='completed')break;
        }
        if($offline) checkExclusiveClient($r);
        if(getenv('BRC_RUN_ID')!==false) {
            echo 'BRC_RESULT='.json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
        }
        if($auto) {
            $status=autoStatus($overallStop,$finished,$attention);
            logLine('AUTO END stop='.$overallStop.' ; status='.$status.' ; indexes='.fmtCount($totalIndexes).' ; duration='.fmtDuration(microtime(true)-$start).' ; persistence_wait_sec='.number_format($persistenceWait,2,'.','').' ; phases='.implode(', ',$finished),$status!=='complete');
            logLine('AUTO STATS AFTER '.autoMetrics($r,$p['db']));
            return $status==='complete'?0:3;
        }
        return 0;
    } catch(Throwable $e) { if(is_array($s)){logLine('PARTIAL SUMMARY '.fmtStats($s));logLine('PARTIAL '.json_encode($s));}logLine('ERROR: '.$e->getMessage(),true);if(($auto??false)&&$r instanceof Redis){logLine('AUTO END stop=error ; status=incomplete ; phases='.implode(', ',$finished??[]),true);logLine('AUTO STATS AFTER '.autoMetrics($r,$p['db']));}return 1; }
    finally{if(is_resource($lock))fclose($lock);}
}
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){try{exit(main(array_slice($argv,1)));}catch(Throwable $e){logLine('ERROR: '.$e->getMessage(),true);exit(1);}}
