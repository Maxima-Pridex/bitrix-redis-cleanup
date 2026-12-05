<?php
declare(strict_types=1);

// Standalone CLI; never bootstrap Bitrix or modify its configuration.
const VERSION = '1.0.0';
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
function globLiteral(string $s): string { return strtr($s, ['\\'=>'\\\\','*'=>'\\*','?'=>'\\?','['=>'\\[',']'=>'\\]']); }
function overlap(string $a, string $b): bool { return $a === '' || $b === '' || str_starts_with($a,$b) || str_starts_with($b,$a); }
function prefixFor(string $sid, string $key, string $mode): ?string {
    $version = $mode === 'legacy' ? 'v1' : 'v1.1';
    $end = match($mode) { 'children'=>'\|IL:\|[a-f0-9]{4}', 'parents'=>'\|IL:', 'legacy'=>'\|IL:(?:\|[a-f0-9]{4})?', default=>throw new RuntimeException('Invalid mode') };
    return preg_match('~\A('.preg_quote($sid.'|'.$version.'|','~').'[a-f0-9]{40})'.$end.'\z~D',$key,$m) === 1 ? $m[1] : null;
}
function targetFor(string $prefix, mixed $decoded, string $mode): ?string {
    if (!is_string($decoded)) return null;
    if ($mode === 'parents') return preg_match('~\A[a-f0-9]{4}\z~D',$decoded) === 1 ? $prefix.'|IL:|'.$decoded : null;
    return preg_match('~\A'.preg_quote($prefix,'~').'\|/[a-f0-9]{2}/[a-f0-9]{32}\.php\z~D',$decoded) === 1 ? $decoded : null;
}
function matchFor(string $sid,string $mode): string {
    return globLiteral($sid).match($mode) {'children'=>'|v1.1|*|IL:|*','parents'=>'|v1.1|*|IL:','legacy'=>'|v1|*',default=>throw new RuntimeException('Invalid mode')};
}
function options(array $args): array {
    $o=['root'=>'/home/bitrix/www','mode'=>'children','apply'=>false,'maintenance'=>false,'resume'=>false,'reset'=>false,'limit'=>1000,'seconds'=>60,'pause-us'=>1000,'page-pause-us'=>20000,'cursor'=>null,'check'=>false];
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
    insist(in_array($o['mode'],['children','parents','legacy'],true),'Invalid --mode');
    insist(!$o['apply'] || $o['mode']==='children' || $o['maintenance'],'Parents/legacy apply requires --maintenance (all cache writers stopped by operator)');
    insist(!$o['reset'] || $o['resume'],'--reset requires --resume');
    insist($o['cursor']===null || (!$o['resume'] && preg_match('~\A[0-9]{1,20}\z~D',$o['cursor'])===1),'Invalid cursor or --resume conflict');
    insist(!$o['check'] || (!$o['apply'] && !$o['resume'] && $o['cursor']===null),'--check is read-only and cannot resume');
    return $o;
}
function sourceCheck(string $root): void {
    foreach(HASHES as $file=>$hash) {
        $p=$root.'/bitrix/modules/main/lib/'.$file;
        insist(is_readable($p) && hash_file('sha256',$p)===$hash,'Unreviewed source changed or missing: '.$file.'; apply disabled until a reviewed release');
    }
}
function configCheck(string $root): array {
    foreach(['/bitrix/.settings_extra.php','/local/.settings.php','/local/.settings_extra.php'] as $extra) insist(!file_exists($root.$extra) && !is_link($root.$extra),'Additional settings detected; review required: '.$extra);
    $f=$root.'/bitrix/.settings.php'; insist(is_readable($f),'Missing .settings.php');
    $s=(static function($file){return require $file;})($f);
    $c=$s['cache']['value']??[]; $r=$c['redis']??[]; $session=$s['session']['value']['handlers']['general']??[];
    $sid=$c['sid']??null; $socket=$r['host']??null; $sp=$session['keyPrefix']??'BX';
    insist(is_string($sid) && strlen($sid)>0 && strlen($sid)<=512 && !str_contains($sid,'|') && !preg_match('/[\x00-\x1f\x7f]/',$sid),'Unsupported cache SID');
    insist(is_string($socket) && str_starts_with($socket,'/') && !str_contains($socket,"\0"),'Only Unix socket profile is supported');
    insist(($c['type']??null)==='redis' && (int)($r['port']??-1)===0 && (int)($r['dbindex']??-1)===0 && (int)($c['serializer']??$r['serializer']??-1)===2 && empty($c['full_clean']),'Unsupported cache profile');
    insist(!isset($c['compression']) && !isset($r['compression']) && !isset($c['compression_level']) && !isset($r['compression_level']),'Explicit compression settings require review');
    insist(($session['type']??null)==='redis' && ($session['host']??null)===$socket && (int)($session['port']??-1)===0 && (int)($session['dbindex']??0)===0 && is_string($sp) && !overlap($sp,$sid.'|v1|') && !overlap($sp,$sid.'|v1.1|'),'Unsupported or overlapping session profile');
    foreach([$r,$session] as $entry) foreach(['password','auth','username','user'] as $k) insist(empty($entry[$k]),'Authenticated Redis profile requires review');
    return ['sid'=>$sid,'socket'=>$socket,'session_prefix'=>$sp,'settings_hash'=>hash_file('sha256',$f)];
}
function infoSection(Redis $r,string $name): array { $i=$r->info($name); insist(is_array($i),'INFO '.$name.' failed'); return $i; }
function connectProfile(array $p): Redis {
    insist(extension_loaded('redis') && phpversion('redis')==='6.3.0' && extension_loaded('igbinary'),'Unreviewed PHP Redis extension or missing igbinary');
    $r=new Redis(); insist($r->connect($p['socket'],0,3.0,null,0,3.0),'Redis connect failed');
    insist($r->select(0),'Cannot select db0');
    insist($r->setOption(Redis::OPT_SERIALIZER,Redis::SERIALIZER_NONE) && $r->setOption(Redis::OPT_COMPRESSION,Redis::COMPRESSION_NONE),'Cannot set raw connection options');
    insist((infoSection($r,'server')['redis_version']??null)==='7.2.17','Unreviewed Redis version');
    insist((infoSection($r,'replication')['role']??null)==='master','Redis is not primary');
    return $r;
}
function decoder(): Redis {
    $d=new Redis(); insist($d->setOption(Redis::OPT_SERIALIZER,Redis::SERIALIZER_IGBINARY) && $d->setOption(Redis::OPT_COMPRESSION,Redis::COMPRESSION_LZ4),'Cannot configure decoder');
    $probe='bitrix-redis-cleanup: binary decoder test'; insist($d->_unpack($d->_pack($probe))===$probe,'Decoder round-trip failed'); return $d;
}
function stateRead(string $file,string $identity,bool $reset): string {
    if ($reset || !is_file($file)) return '0';
    $v=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    insist(is_array($v) && isset($v['identity'],$v['cursor']) && is_string($v['cursor']) && preg_match('~\A[0-9]{1,20}\z~D',$v['cursor'])===1,'Invalid checkpoint; use --resume --reset');
    return $v['identity']===$identity ? $v['cursor'] : '0';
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
function logLine(string $msg,bool $error=false): void {
    $line=date('c').' '.$msg.PHP_EOL;
    $file=__DIR__.'/bitrix_redis_cleanup.log'; $old=$file.'.1';
    // Both files are pre-created by the installer: the code directory is not writable by bitrix.
    if(is_file($file) && !is_link($file)) {
        $fp=@fopen($file,'c+');
        if($fp!==false) {
            try {
                if(flock($fp,LOCK_EX)) {
                    $size=fstat($fp)['size']??0;
                    if($size>=5*1024*1024 && is_file($old) && !is_link($old)) {
                        $back=@fopen($old,'wb');
                        if($back!==false) { rewind($fp); $copied=stream_copy_to_stream($fp,$back); fclose($back); if($copied===$size) ftruncate($fp,0); }
                    }
                    fseek($fp,0,SEEK_END); if(fwrite($fp,$line)!==strlen($line)) fwrite(STDERR,"WARNING: log write incomplete\n"); fflush($fp);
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
    foreach([$p.'|IL:',$v1.'|BL:',$v1.'|needClean',$v1.'|/ab/'.str_repeat('b',32).'.php'] as $bad) insist(prefixFor($sid,$bad,'legacy')===null,'legacy exclusion');
    $ref=$p.'|/ab/'.str_repeat('b',32).'.php'; insist(targetFor($p,$ref,'children')===$ref,'reference');
    foreach(['PHPSESSID:abc',$ref.'|old',$v1.'|/ab/'.str_repeat('b',32).'.php',null] as $bad) insist(targetFor($p,$bad,'children')===null,'reference exclusion');
    insist(targetFor($p,'c0ea','parents')===$p.'|IL:|c0ea' && targetFor($p,'bad','parents')===null,'parent reference');
    insist(!overlap('PHPSESSID:',$sid.'|v1.1|') && overlap($sid,$sid.'|v1.1|'),'session separation');
    insist(globLiteral('a[*]?\\')==='a\\[\\*\\]\\?\\\\','glob escape');
    insist(options([])['apply']===false,'dry-run default');
    foreach([['--mode=parents','--apply'],['--mode=legacy','--apply'],['--resume','--cursor=0'],['--limit=0'],['--apply','--check']] as $bad) { $rejected=false; try{options($bad);}catch(RuntimeException){$rejected=true;} insist($rejected,'unsafe args accepted'); }
    $tmp=tempnam(sys_get_temp_dir(),'brc-'); insist(is_string($tmp),'test temp file'); unlink($tmp);
    try{stateWrite($tmp,'a','42'); insist(stateRead($tmp,'a',false)==='42' && stateRead($tmp,'b',false)==='0' && stateRead($tmp,'a',true)==='0','checkpoint');}finally{if(is_file($tmp)) unlink($tmp);}
    insist(fmtCount(180740)==='180 740' && fmtCount(0)==='0','count format');
    insist(fmtDuration(600.13)==='00:10:00.13' && fmtDuration(59.999)==='00:01:00.00' && fmtDuration(3661.25)==='01:01:01.25','duration format');
    insist(fmtBytes(60474496)==='57.67 MiB' && fmtBytes(-60474496,true)==='-57.67 MiB' && fmtBytes(1024,true)==='+1.00 KiB' && fmtBytes(null)==='unknown','memory format');
    insist(fmtStats(['indexes'=>180740,'invalid'=>0])==='indexes=180 740; invalid=0','stats format');
    echo "Self-test OK (filters, option guards, checkpoints, log formatting; no Redis connection)\n";
}
function help(): void {
    echo <<<'HELP'
bitrix-redis-cleanup 1.0.0
php bitrix_redis_cleanup.php [--root=/home/bitrix/www] [--mode=children|parents|legacy]
  [--apply] [--maintenance] [--limit=1000] [--seconds=60]
  [--resume [--reset] | --cursor=0] [--pause-us=1000] [--page-pause-us=20000]
  --check       Validate source/config/connection/decoder only
  --self-test   Local unit checks, no Redis
  --help        This help
Default: dry-run, child indexes only. Parents/legacy apply requires offline maintenance.
Resume checkpoints are separate by mode and dry-run/apply. Limits checked at page boundaries.
HELP;
    echo PHP_EOL;
}
function main(array $args): int {
    if($args===['--help']) {help(); return 0;}
    if($args===['--self-test']) {selfTest();return 0;}
    $o=options($args); $start=microtime(true); $lock=null; $r=null; $s=null;
    try {
        if(function_exists('posix_geteuid')) insist(posix_geteuid()!==0,'Run as bitrix, not root');
        insist(is_writable(__DIR__.'/bitrix_redis_cleanup.log') && is_writable(__DIR__.'/bitrix_redis_cleanup.log.1'),'Log files not writable; run installer');
        $lock=fopen(__DIR__.'/state/cleanup.lock','c'); insist(is_resource($lock) && flock($lock,LOCK_EX|LOCK_NB),'Another run is active or lock unavailable');
        $root=realpath($o['root']); insist(is_string($root),'Invalid Bitrix root');
        sourceCheck($root); $p=configCheck($root); $r=connectProfile($p); $d=decoder();
        $run=infoSection($r,'server')['run_id']??null; insist(is_string($run) && $run!=='','Redis run_id unavailable');
        if($o['check']) {logLine('CHECK OK version='.VERSION.' sid='.$p['sid'].' session_prefix='.$p['session_prefix'].' db=0 run_id='.$run);return 0;}
        $mode=$o['mode']; $apply=$o['apply']; $sid=$p['sid'];
        $id=hash('sha256',json_encode([VERSION,HASHES,$root,$p,$run,$mode,$apply],JSON_THROW_ON_ERROR));
        $file=__DIR__.'/state/'.$mode.'-'.($apply?'apply':'dry').'.json';
        $cursor=$o['resume']?stateRead($file,$id,$o['reset']):($o['cursor']??'0'); $initial=$cursor;
        $s=['indexes'=>0,'members'=>0,'absent'=>0,'live'=>0,'removed'=>0,'invalid'=>0,'large_skipped'=>0,'other_skipped'=>0,'pages'=>0,'legacy_candidates'=>0,'legacy_unlinked'=>0];
        $before=infoSection($r,'memory')['used_memory']??null;
        logLine('START version='.VERSION.' mode='.$mode.' '.($apply?'APPLY':'DRY-RUN').' cursor='.$cursor.' run_id='.$run.' used_memory_before='.$before.' ('.fmtBytes($before).')');
        $stop='completed'; $lastCheckpoint=microtime(true);
        do {
            // Fail closed on a changed source/config. No automatic approval of new hashes.
            if($s['pages']%10===0) {
                sourceCheck($root); insist(configCheck($root)===$p,'Settings changed during run');
                insist((infoSection($r,'server')['run_id']??null)===$run,'Redis restarted during run');
                $persist=infoSection($r,'persistence');
                if(!empty($persist['rdb_bgsave_in_progress']) || !empty($persist['aof_rewrite_in_progress']) || !empty($persist['loading'])) {$stop='persistence busy';break;}
            }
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
            if($cursor==='0')break;
            if($s['indexes']>=$o['limit']){$stop='index limit';break;}
            if(microtime(true)-$start>=$o['seconds']){$stop='time limit';break;}
            usleep($o['page-pause-us']);
        }while(true);
        if($o['resume'])stateWrite($file,$id,$cursor);
        $after=infoSection($r,'memory')['used_memory']??null;
        $elapsed=microtime(true)-$start;
        $delta=is_numeric($before)&&is_numeric($after)?$after-$before:null;
        logLine('SUMMARY '.fmtStats($s));
        logLine(json_encode($s,JSON_THROW_ON_ERROR));
        logLine('END stop='.$stop.' elapsed_sec='.number_format($elapsed,2,'.','').' next_cursor='.$cursor.' initial_cursor='.$initial.' run_id='.$run.' used_memory_after='.$after.' memory_delta_bytes='.($delta??'unknown').' | duration='.fmtDuration($elapsed).' ; memory='.fmtBytes($before).' -> '.fmtBytes($after).' ; delta='.fmtBytes($delta,true));
        return 0;
    } catch(Throwable $e) { if(is_array($s)){logLine('PARTIAL SUMMARY '.fmtStats($s));logLine('PARTIAL '.json_encode($s));}logLine('ERROR: '.$e->getMessage(),true);return 1; }
    finally{if(is_resource($lock))fclose($lock);}
}
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){try{exit(main(array_slice($argv,1)));}catch(Throwable $e){logLine('ERROR: '.$e->getMessage(),true);exit(1);}}
